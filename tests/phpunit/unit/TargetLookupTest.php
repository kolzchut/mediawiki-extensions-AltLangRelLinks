<?php

namespace MediaWiki\Extension\AltLangRelLinks\Tests\Unit;

use MediaWiki\Extension\AltLangRelLinks\TargetLookup;
use MediaWikiUnitTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * @covers \MediaWiki\Extension\AltLangRelLinks\TargetLookup
 */
class TargetLookupTest extends MediaWikiUnitTestCase {
	use HubTestTrait;

	/**
	 * The Russian wiki: a translated page, an untranslated one (a redirect to
	 * the Hebrew page, as TranslationManager creates it), a renamed one, and a
	 * redirect whose redirect row is missing.
	 */
	private function newRussianDb(): IReadableDatabase {
		return $this->newHubDb(
			[
				'0:Пособие' => self::pageRow( 1, NS_MAIN, 'Пособие' ),
				'0:Не_переведено' => self::pageRow( 2, NS_MAIN, 'Не_переведено', true ),
				'0:Старое' => self::pageRow( 3, NS_MAIN, 'Старое', true ),
				'0:Без_строки' => self::pageRow( 4, NS_MAIN, 'Без_строки', true ),
			],
			[
				2 => [ 'rd_namespace' => NS_MAIN, 'rd_title' => 'דמי_אבטלה', 'rd_interwiki' => 'he' ],
				3 => [ 'rd_namespace' => NS_MAIN, 'rd_title' => 'Пособие', 'rd_interwiki' => '' ],
			],
			[]
		);
	}

	private function newLookup( IReadableDatabase $db, int $expectedReads = -1 ): TargetLookup {
		$provider = $this->createMock( IConnectionProvider::class );
		$method = $expectedReads < 0
			? $provider->method( 'getReplicaDatabase' )
			: $provider->expects( $this->exactly( $expectedReads ) )->method( 'getReplicaDatabase' );
		$method->with( 'kz_ru' )->willReturn( $db );
		return new TargetLookup(
			$provider,
			new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ),
			'site'
		);
	}

	public static function provideFetch() {
		return [
			'translated page' => [ 'Пособие', TargetLookup::PAGE ],
			'untranslated page' => [ 'Не_переведено', TargetLookup::OFFSITE_REDIRECT ],
			'redirect within the wiki' => [ 'Старое', TargetLookup::LOCAL_REDIRECT ],
			'redirect without its redirect row' => [ 'Без_строки', TargetLookup::LOCAL_REDIRECT ],
			'missing page' => [ 'Нет', TargetLookup::MISSING ],
		];
	}

	/**
	 * @dataProvider provideFetch
	 */
	public function testFetch( string $dbKey, string $status ) {
		$this->assertSame(
			$status,
			$this->newLookup( $this->newRussianDb() )->fetch( $this->newRussianDb(), NS_MAIN, $dbKey )
		);
	}

	public function testEmptyTitleIsMissingWithoutARead() {
		$this->assertSame(
			TargetLookup::MISSING,
			$this->newLookup( $this->newRussianDb(), 0 )->getStatus( 'kz_ru', NS_MAIN, '' )
		);
	}

	public function testStatusIsCachedUntilPurged() {
		$lookup = $this->newLookup( $this->newRussianDb(), 2 );
		$this->assertSame( TargetLookup::OFFSITE_REDIRECT, $lookup->getStatus( 'kz_ru', NS_MAIN, 'Не_переведено' ) );
		$this->assertSame( TargetLookup::OFFSITE_REDIRECT, $lookup->getStatus( 'kz_ru', NS_MAIN, 'Не_переведено' ) );
		$lookup->purge( 'kz_ru', NS_MAIN, 'Не_переведено' );
		$this->assertSame( TargetLookup::OFFSITE_REDIRECT, $lookup->getStatus( 'kz_ru', NS_MAIN, 'Не_переведено' ) );
	}
}
