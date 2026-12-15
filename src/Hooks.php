<?php
/**
 * WikiRights AltLangRelLinks extension
 *
 * Adds a `<link rel="alternate" hreflang="">` for each language version of a
 * content page, and a `<link rel="canonical">` to wiki pages that lack one.
 */

namespace MediaWiki\Extension\AltLangRelLinks;

use LocalisationCache;
use MediaWiki\Config\Config;
use MediaWiki\Hook\LinksUpdateCompleteHook;
use MediaWiki\Hook\PageMoveCompleteHook;
use MediaWiki\Language\LanguageCode;
use MediaWiki\Languages\LanguageConverterFactory;
use MediaWiki\Languages\LanguageFactory;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Output\Hook\BeforePageDisplayHook;
use MediaWiki\Output\OutputPage;
use MediaWiki\Page\Hook\PageDeleteCompleteHook;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\IConnectionProvider;

class Hooks implements
	BeforePageDisplayHook,
	LinksUpdateCompleteHook,
	PageDeleteCompleteHook,
	PageMoveCompleteHook
{

	/** @var array<string,string> language code => wiki ID */
	private array $wikis;
	private ?string $hubLanguage;
	private ?HubLookup $hubLookup = null;
	private ?TargetLookup $targetLookup = null;
	/** @var WikiNamespaces[] by language */
	private array $wikiNamespaces = [];

	public function __construct(
		private readonly Config $config,
		private readonly IConnectionProvider $connectionProvider,
		private readonly WANObjectCache $wanCache,
		private readonly NamespaceInfo $namespaceInfo,
		private readonly LanguageFactory $languageFactory,
		private readonly LanguageConverterFactory $languageConverterFactory,
		private readonly TitleFactory $titleFactory,
		private readonly LocalisationCache $localisationCache
	) {
		$this->wikis = (array)$config->get( 'AltLangRelLinksWikis' );
		$hub = $config->get( 'AltLangRelLinksHubLanguage' );
		$this->hubLanguage = ( is_string( $hub ) && isset( $this->wikis[$hub] ) ) ? $hub : null;
	}

	/**
	 * @inheritDoc
	 */
	public function onBeforePageDisplay( $out, $skin ): void {
		$title = $out->getTitle();
		if ( !$title || !$title->canExist() ) {
			return;
		}
		$this->addCanonicalLink( $out, $title );
		$this->addAlternateLinks( $out, $title );
	}

	/**
	 * Add a canonical link the way core does when $wgEnableCanonicalServerLink
	 * is on, for wiki pages only. A canonical URL someone already set (core sets
	 * one when following a redirect) is left alone, and so is everything when
	 * core is configured to emit the link itself.
	 */
	private function addCanonicalLink( OutputPage $out, Title $title ): void {
		if ( !$this->config->get( 'AltLangRelLinksCanonical' )
			|| $this->config->get( MainConfigNames::EnableCanonicalServerLink )
			|| $out->getCanonicalUrl() !== false
			|| !$out->isArticleRelated()
		) {
			return;
		}

		$query = [];
		$action = $out->getContext()->getActionName();
		if ( in_array( $action, [ 'history', 'info' ], true ) ) {
			// These describe the page rather than show it.
			$query['action'] = $action;
		} elseif ( !$this->languageConverterFactory->isConversionDisabled() ) {
			$variant = $this->languageConverterFactory
				->getLanguageConverter( $title->getPageLanguage() )
				->getURLVariant();
			if ( $variant ) {
				$query['variant'] = $variant;
			}
		}

		$out->setCanonicalUrl( $title->getCanonicalURL( $query ) );
	}

	private function addAlternateLinks( OutputPage $out, Title $title ): void {
		if ( !$out->isArticle()
			|| !$out->isRevisionCurrent()
			|| $out->getContext()->getActionName() !== 'view'
			|| !$this->isAlternateNamespace( $title->getNamespace() )
			|| !$title->exists()
		) {
			return;
		}

		// The wiki's language, not the reader's interface language.
		$currentLanguage = (string)$this->config->get( MainConfigNames::LanguageCode );
		$builder = new LanguageSetBuilder(
			array_keys( $this->wikis ),
			$this->hubLanguage,
			(bool)$this->config->get( 'AltLangRelLinksXDefault' )
		);
		$ownLinks = LanguageSetBuilder::parseLanguageLinks( $out->getLanguageLinks() );

		$hub = null;
		$hubTitle = $builder->getHubTitle( $currentLanguage, $ownLinks );
		if ( $hubTitle !== null ) {
			try {
				$hub = $this->getHubLookup()->lookup( $hubTitle );
			} catch ( DBError $e ) {
				// Fall back to the page's own links rather than fail the view.
				LoggerFactory::getInstance( 'AltLangRelLinks' )->warning(
					'Hub lookup failed for {title}: {error}',
					[ 'title' => $hubTitle, 'error' => $e->getMessage() ]
				);
			}
		}

		$set = $builder->build( $currentLanguage, $title->getPrefixedText(), $ownLinks, $hub );

		$urls = [];
		foreach ( $set['links'] as $lang => $text ) {
			if ( $lang === $currentLanguage ) {
				$urls[$lang] = $title->getCanonicalURL();
				continue;
			}
			if ( !$this->isServedByItsWiki( $lang, $text ) ) {
				continue;
			}
			$url = $this->getInterlanguageUrl(
				$lang,
				$this->getWikiNamespaces( $lang )->normaliseTitle( $text )
			);
			if ( $url !== null ) {
				$urls[$lang] = $url;
			}
		}
		if ( count( $urls ) < 2 ) {
			return;
		}
		foreach ( $urls as $lang => $url ) {
			$out->addLink( [
				'rel' => 'alternate',
				'hreflang' => LanguageCode::bcp47( $lang ),
				'href' => $url,
			] );
		}
		if ( $set['xDefault'] !== null && isset( $urls[$set['xDefault']] ) ) {
			$out->addLink( [
				'rel' => 'alternate',
				'hreflang' => 'x-default',
				'href' => $urls[$set['xDefault']],
			] );
		}
	}

	private function isAlternateNamespace( int $namespace ): bool {
		$namespaces = $this->config->get( 'AltLangRelLinksNamespaces' );
		return $namespaces === null
			? $this->namespaceInfo->isContent( $namespace )
			: in_array( $namespace, (array)$namespaces, true );
	}

	/**
	 * Whether the version named $text exists on the wiki for $lang and is served
	 * there. A missing page answers 404, and an untranslated page is a redirect
	 * to the Hebrew page that answers 302, so neither may be an alternate.
	 * A page that redirects within its own wiki is served there as the page it
	 * leads to, so it is kept only when that page is in an alternate namespace.
	 * A redirect into a namespace outside them, such as main's limbo namespace,
	 * serves a page that is noindex or that has no alternates of its own.
	 */
	private function isServedByItsWiki( string $lang, string $text ): bool {
		if ( !isset( $this->wikis[$lang] ) ) {
			// No wiki to ask, as with an empty $wgAltLangRelLinksWikis.
			return true;
		}
		[ $namespace, $dbKey ] = HubLookup::splitTitle(
			$text,
			$this->getWikiNamespaces( $lang ),
			$this->languageFactory->getLanguage( $lang )
		);
		try {
			$target = $this->getTargetLookup()->getTarget( $this->wikis[$lang], $namespace, $dbKey );
		} catch ( DBError $e ) {
			// Keep the alternate rather than fail the view.
			LoggerFactory::getInstance( 'AltLangRelLinks' )->warning(
				'Target lookup failed for {lang}:{title}: {error}',
				[ 'lang' => $lang, 'title' => $text, 'error' => $e->getMessage() ]
			);
			return true;
		}
		if ( $target['status'] === TargetLookup::LOCAL_REDIRECT ) {
			// A redirect whose target could not be read is kept, as before.
			return $target['redirectNamespace'] === null
				|| $this->isAlternateNamespace( $target['redirectNamespace'] );
		}
		return $target['status'] === TargetLookup::PAGE;
	}

	private function getInterlanguageUrl( string $lang, string $text ): ?string {
		$target = $this->titleFactory->newFromText( "$lang:$text" );
		if ( !$target || $target->getInterwiki() !== $lang ) {
			return null;
		}
		return $target->getCanonicalURL();
	}

	/**
	 * On the hub wiki, a page's interlanguage links may just have changed.
	 *
	 * @inheritDoc
	 */
	public function onLinksUpdateComplete( $linksUpdate, $ticket ) {
		$page = $linksUpdate->getTitle();
		if ( $this->isHubWiki() ) {
			$this->getHubLookup()->purge( $page->getNamespace(), $page->getDBkey() );
		}
		// The page may have just been created, or turned from a redirect into a
		// translation.
		$this->purgeTarget( $page->getNamespace(), $page->getDBkey() );
	}

	/**
	 * @inheritDoc
	 */
	public function onPageDeleteComplete(
		$page, $deleter, $reason, $pageID, $deletedRev, $logEntry, $archivedRevisionCount
	) {
		if ( $this->isHubWiki() ) {
			$this->getHubLookup()->purge( $page->getNamespace(), $page->getDBkey() );
		}
		$this->purgeTarget( $page->getNamespace(), $page->getDBkey() );
	}

	/**
	 * A move without a redirect leaves no page behind, and no links update for
	 * the old title.
	 *
	 * @inheritDoc
	 */
	public function onPageMoveComplete( $old, $new, $user, $pageid, $redirid, $reason, $revision ) {
		$this->purgeTarget( $old->getNamespace(), $old->getDBkey() );
		$this->purgeTarget( $new->getNamespace(), $new->getDBkey() );
	}

	/**
	 * Clear the cached target status of a page of the current wiki, when the
	 * current wiki is one of the farm's language wikis.
	 */
	private function purgeTarget( int $namespace, string $dbKey ): void {
		$wiki = WikiMap::getCurrentWikiId();
		if ( in_array( $wiki, $this->wikis, true ) ) {
			$this->getTargetLookup()->purge( $wiki, $namespace, $dbKey );
		}
	}

	private function isHubWiki(): bool {
		return $this->hubLanguage !== null
			&& WikiMap::getCurrentWikiId() === $this->wikis[$this->hubLanguage];
	}

	/**
	 * The namespace names of the language wiki for $lang, as that wiki has them.
	 */
	private function getWikiNamespaces( string $lang ): WikiNamespaces {
		if ( !isset( $this->wikiNamespaces[$lang] ) ) {
			$configured = (array)$this->config->get( 'AltLangRelLinksNamespaceNames' );
			$this->wikiNamespaces[$lang] = WikiNamespaces::newFromServices(
				$this->localisationCache,
				$this->namespaceInfo,
				$lang,
				(array)( $configured[$lang] ?? [] )
			);
		}
		return $this->wikiNamespaces[$lang];
	}

	private function getTargetLookup(): TargetLookup {
		$this->targetLookup ??= new TargetLookup(
			$this->connectionProvider,
			$this->wanCache,
			$this->getSiteKey()
		);
		return $this->targetLookup;
	}

	/**
	 * Every wiki of a site shares the canonical server, and main and teen do not.
	 */
	private function getSiteKey(): string {
		return md5( (string)$this->config->get( MainConfigNames::CanonicalServer ) );
	}

	private function getHubLookup(): HubLookup {
		$this->hubLookup ??= new HubLookup(
			$this->connectionProvider,
			$this->wanCache,
			$this->languageFactory->getLanguage( $this->hubLanguage ),
			$this->getWikiNamespaces( $this->hubLanguage ),
			$this->wikis[$this->hubLanguage],
			$this->getSiteKey()
		);
		return $this->hubLookup;
	}
}
