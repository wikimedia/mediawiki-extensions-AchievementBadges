<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use MediaWiki\Extension\AchievementBadges\AchievementManager;
use MediaWiki\Extension\AchievementBadges\AchievementStatistics;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\MainConfigNames;
use MediaWikiIntegrationTestCase;

/**
 * @group AchievementBadges
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\AchievementStatistics
 */
class AchievementStatisticsTest extends MediaWikiIntegrationTestCase {

	private function getStatistics(): AchievementStatistics {
		return $this->getServiceContainer()->getService( 'AchievementBadgesAchievementStatistics' );
	}

	private function getManager(): AchievementManager {
		return $this->getServiceContainer()->getService( 'AchievementBadgesAchievementManager' );
	}

	private function awardToNewUser( bool $instant, int $stats = 0 ): void {
		$user = $this->getMutableTestUser()->getUser();
		if ( $instant ) {
			$this->getManager()->award( 'test-instant', $user );
		}
		if ( $stats > 0 ) {
			$this->getManager()->awardForStats( 'test-stats', $user, $stats );
		}
	}

	/**
	 * Four users earn the instant achievement. Two of them reach the first level of the stats
	 * achievement and one of them reaches the second level.
	 */
	private function addAchievements(): void {
		$this->overrideConfigValues( [
			Constants::CONFIG_KEY_ACHIEVEMENTS => [
				'test-instant' => [ 'type' => 'instant' ],
				'test-stats' => [ 'type' => 'stats', 'thresholds' => [ 1, 10 ] ],
				'test-disabled' => [ 'type' => 'instant' ],
			],
			Constants::CONFIG_KEY_DISABLED_ACHIEVEMENTS => [ 'test-disabled' ],
		] );
		$this->awardToNewUser( true, 10 );
		$this->awardToNewUser( true, 1 );
		$this->awardToNewUser( true );
		$this->awardToNewUser( true );
	}

	private const EXPECTED = [
		'test-instant' => 100.0,
		'test-stats-0' => 50.0,
		'test-stats-1' => 25.0,
	];

	public function testWithoutMiserMode() {
		$this->overrideConfigValue( MainConfigNames::MiserMode, false );
		$this->setMainCache( CACHE_HASH );
		$this->addAchievements();

		$this->assertEquals( self::EXPECTED, $this->getStatistics()->getEarnedPercentages() );

		// Kept in the cache for a day
		$this->awardToNewUser( false, 1 );
		$this->assertEquals( self::EXPECTED, $this->getStatistics()->getEarnedPercentages() );
	}

	public function testWithMiserMode() {
		$this->overrideConfigValue( MainConfigNames::MiserMode, true );
		$this->addAchievements();
		$statistics = $this->getStatistics();

		$this->assertSame( [], $statistics->getEarnedPercentages(), 'Empty until the cache is updated' );

		$statistics->updateQueryCache( $this->getDb() );
		$this->assertEquals( self::EXPECTED, $statistics->getEarnedPercentages() );

		// Not changed until the next update
		$this->awardToNewUser( false, 1 );
		$this->assertEquals( self::EXPECTED, $statistics->getEarnedPercentages() );

		$statistics->updateQueryCache( $this->getDb() );
		$this->assertEquals( [
			'test-instant' => 80.0,
			'test-stats-0' => 60.0,
			'test-stats-1' => 20.0,
		], $statistics->getEarnedPercentages() );
	}

	public function testSpecialPageCacheUpdateIsRegistered() {
		$this->assertArrayHasKey(
			AchievementStatistics::QUERY_CACHE_TYPE,
			$this->getConfVar( MainConfigNames::SpecialPageCacheUpdates )
		);
	}
}
