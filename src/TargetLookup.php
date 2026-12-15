<?php

namespace MediaWiki\Extension\AltLangRelLinks;

use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Tells whether an alternate's target page can be served from its own wiki.
 *
 * An interlanguage link can name a page that does not exist on the target
 * wiki, which answers 404, or a page that is a redirect to another wiki. The
 * second is how a language wiki holds an untranslated page: TranslationManager
 * creates it as `#REDIRECT [[he:...]]`, and MediaWiki answers it with a 302 to
 * the Hebrew page. Neither may be an hreflang alternate.
 *
 * The page row is read from the target wiki's database through the load
 * balancer, as HubLookup reads the hub. Results are held in the WAN cache,
 * which every wiki of a site shares, and each wiki clears the entry for one of
 * its own pages when that page is edited, moved or deleted.
 */
class TargetLookup {

	/** The page exists and is not a redirect */
	public const PAGE = 'page';
	/** The page redirects to another page of the same wiki */
	public const LOCAL_REDIRECT = 'local-redirect';
	/** The page redirects to another wiki */
	public const OFFSITE_REDIRECT = 'offsite-redirect';
	/** There is no such page */
	public const MISSING = 'missing';

	/** Upper bound on staleness, should a purge be missed */
	private const TTL = WANObjectCache::TTL_HOUR;

	private const CACHE_VERSION = 1;

	/**
	 * @param IConnectionProvider $connectionProvider
	 * @param WANObjectCache $wanCache
	 * @param string $site Tells this site's cache keys from another site's,
	 *  since main and teen both have a kz_ar
	 */
	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly WANObjectCache $wanCache,
		private readonly string $site
	) {
	}

	/**
	 * @param string $wiki The target's wiki ID (database domain)
	 * @param int $namespace
	 * @param string $dbKey
	 * @return string One of the class constants
	 */
	public function getStatus( string $wiki, int $namespace, string $dbKey ): string {
		if ( $dbKey === '' ) {
			return self::MISSING;
		}
		return $this->wanCache->getWithSetCallback(
			$this->makeKey( $wiki, $namespace, $dbKey ),
			self::TTL,
			fn () => $this->fetch( $this->connectionProvider->getReplicaDatabase( $wiki ), $namespace, $dbKey )
		);
	}

	/**
	 * Clear the cached entry for a page of the given wiki.
	 */
	public function purge( string $wiki, int $namespace, string $dbKey ): void {
		$this->wanCache->delete( $this->makeKey( $wiki, $namespace, $dbKey ) );
	}

	/**
	 * @return string One of the class constants
	 */
	public function fetch( IReadableDatabase $dbr, int $namespace, string $dbKey ): string {
		$page = $dbr->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_is_redirect' ] )
			->from( 'page' )
			->where( [ 'page_namespace' => $namespace, 'page_title' => $dbKey ] )
			->caller( __METHOD__ )
			->fetchRow();
		if ( !$page ) {
			return self::MISSING;
		}
		if ( !$page->page_is_redirect ) {
			return self::PAGE;
		}
		$target = $dbr->newSelectQueryBuilder()
			->select( [ 'rd_namespace', 'rd_title', 'rd_interwiki' ] )
			->from( 'redirect' )
			->where( [ 'rd_from' => (int)$page->page_id ] )
			->caller( __METHOD__ )
			->fetchRow();
		// Without its redirect row the target cannot be told from here. Such a
		// page is kept, as every alternate was before this check.
		return ( $target && (string)$target->rd_interwiki !== '' )
			? self::OFFSITE_REDIRECT
			: self::LOCAL_REDIRECT;
	}

	private function makeKey( string $wiki, int $namespace, string $dbKey ): string {
		return $this->wanCache->makeGlobalKey(
			'altlangrellinks-target',
			self::CACHE_VERSION,
			$this->site,
			$wiki,
			$namespace,
			md5( $dbKey )
		);
	}
}
