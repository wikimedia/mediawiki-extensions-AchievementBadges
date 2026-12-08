<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use MediaWiki\Api\ApiUsageException;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\AchievementBadges\Backfill\CollaboratedPageFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\SignUpFinder;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group AchievementBadges
 * @group API
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\Api\ApiBackfillAchievements
 * @covers \MediaWiki\Extension\AchievementBadges\Job\BackfillAchievementsJob
 * @covers \MediaWiki\Extension\AchievementBadges\AchievementBackfiller
 */
class ApiBackfillAchievementsTest extends ApiTestCase {

	private User $creator;

	/** @inheritDoc */
	protected function setUp(): void {
		parent::setUp();
		// Pages made before the achievements existed
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [] );
		$this->creator = $this->getMutableTestUser()->getUser();
		$time = 1700000000;
		$edit = function ( User $user ) use ( &$time ) {
			$time += 86400;
			ConvertibleTimestamp::setFakeTime( $time );
			$this->assertStatusGood( $this->editPage(
				Title::makeTitle( NS_MAIN, 'Backfill API' ),
				"Edit $time",
				'',
				NS_MAIN,
				$user
			) );
		};
		$edit( $this->creator );
		$edit( $this->getMutableTestUser()->getUser() );
		$edit( $this->getMutableTestUser()->getUser() );
		ConvertibleTimestamp::setFakeTime( false );

		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_COLLABORATED_PAGE => [
				'type' => 'stats',
				'backfill' => CollaboratedPageFinder::SPEC,
				'thresholds' => [ 1, 2, 5 ],
			],
			Constants::ACHV_KEY_SIGN_UP => [ 'type' => 'instant', 'backfill' => SignUpFinder::SPEC ],
		] );
	}

	private function getEarned(): array {
		return $this->getDb()->newSelectQueryBuilder()
			->select( 'log_action' )
			->from( 'logging' )
			->where( [
				'log_type' => Constants::LOG_TYPE,
				'log_actor' => $this->creator->getActorId(),
			] )
			->caller( __METHOD__ )
			->fetchFieldValues();
	}

	private function countNotifications(): int {
		return $this->getDb()->newSelectQueryBuilder()
			->select( '1' )
			->from( 'echo_event' )
			->where( [ 'event_type' => Constants::EVENT_KEY_EARN ] )
			->caller( __METHOD__ )
			->fetchRowCount();
	}

	private function getManager(): User {
		return $this->getMutableTestUser( [ 'achievement-manager' ] )->getUser();
	}

	public function testDryRun() {
		[ $result ] = $this->doApiRequestWithToken( [
			'action' => 'backfillachievements',
			'key' => Constants::ACHV_KEY_COLLABORATED_PAGE,
			'dryrun' => true,
		], null, $this->getManager() );

		$this->assertSame( [
			'key' => Constants::ACHV_KEY_COLLABORATED_PAGE,
			'dryrun' => true,
			'levels' => [
				[ 'level' => 0, 'count' => 1 ],
				[ 'level' => 1, 'count' => 1 ],
			],
			'total' => 2,
		], $result['backfillachievements'] );
		$this->assertSame( [], $this->getEarned() );
	}

	public function testQueuesOnlyTheGivenAchievement() {
		[ $result ] = $this->doApiRequestWithToken( [
			'action' => 'backfillachievements',
			'key' => Constants::ACHV_KEY_COLLABORATED_PAGE,
		], null, $this->getManager() );
		$this->assertTrue( $result['backfillachievements']['queued'] );
		$this->assertSame( [], $this->getEarned() );

		$this->runJobs();
		$this->assertSame(
			[ Constants::ACHV_KEY_COLLABORATED_PAGE, Constants::ACHV_KEY_COLLABORATED_PAGE ],
			$this->getEarned()
		);
	}

	public function testNotify() {
		$this->markTestSkippedIfExtensionNotLoaded( 'Echo' );
		$this->doApiRequestWithToken( [
			'action' => 'backfillachievements',
			'key' => Constants::ACHV_KEY_COLLABORATED_PAGE,
			'notify' => true,
		], null, $this->getManager() );
		$this->runJobs();
		DeferredUpdates::doUpdates();
		$this->assertSame( 2, $this->countNotifications() );
	}

	public function testNeedsTheRight() {
		$this->expectException( ApiUsageException::class );
		$this->doApiRequestWithToken( [
			'action' => 'backfillachievements',
			'key' => Constants::ACHV_KEY_COLLABORATED_PAGE,
			'dryrun' => true,
		], null, $this->getTestSysop()->getUser() );
	}
}
