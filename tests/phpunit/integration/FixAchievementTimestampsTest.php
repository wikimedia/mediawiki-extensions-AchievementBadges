<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use ManualLogEntry;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Extension\AchievementBadges\Maintenance\FixAchievementTimestamps;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IResultWrapper;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group AchievementBadges
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\Maintenance\FixAchievementTimestamps
 */
class FixAchievementTimestampsTest extends MaintenanceBaseTestCase {

	/** @inheritDoc */
	protected function getMaintenanceClass() {
		return FixAchievementTimestamps::class;
	}

	private function registerAchievements(): void {
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_SIGN_UP => [ 'type' => 'instant' ],
			Constants::ACHV_KEY_EDIT_PAGE => [ 'type' => 'stats', 'thresholds' => [ 1, 2 ] ],
			Constants::ACHV_KEY_ANNIVERSARY => [ 'type' => 'stats', 'thresholds' => [ 1, 2 ] ],
		] );
	}

	private function getTimestamps( User $user ): IResultWrapper {
		return $this->getDb()->newSelectQueryBuilder()
			->select( [ 'log_action', 'log_timestamp' ] )
			->from( 'logging' )
			->join( 'actor', null, 'actor_id = log_actor' )
			->where( [ 'log_type' => Constants::LOG_TYPE, 'actor_user' => $user->getId() ] )
			->orderBy( 'log_id' )
			->caller( __METHOD__ )
			->fetchResultSet();
	}

	private function makeUserWithLateAchievements(): User {
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [] );
		ConvertibleTimestamp::setFakeTime( '20200301000000' );
		$user = $this->getMutableTestUser()->getUser();
		ConvertibleTimestamp::setFakeTime( '20200302000000' );
		$this->editPage( 'Fix test 1', 'lorem', '', NS_MAIN, $user );
		ConvertibleTimestamp::setFakeTime( '20200303000000' );
		$this->editPage( 'Fix test 2', 'lorem', '', NS_MAIN, $user );

		// All recorded at once, long after they were earned
		$this->registerAchievements();
		ConvertibleTimestamp::setFakeTime( '20230101000000' );
		$manager = $this->getServiceContainer()->getService( 'AchievementBadgesAchievementManager' );
		$manager->award( Constants::ACHV_KEY_SIGN_UP, $user );
		$manager->awardForStats( Constants::ACHV_KEY_EDIT_PAGE, $user, 2 );
		$manager->awardForStats( Constants::ACHV_KEY_ANNIVERSARY, $user, 2 );
		ConvertibleTimestamp::setFakeTime( false );
		return $user;
	}

	public function testFix() {
		$user = $this->makeUserWithLateAchievements();

		$this->maintenance->execute();

		$actual = [];
		foreach ( $this->getTimestamps( $user ) as $row ) {
			$actual[] = [ $row->log_action, $row->log_timestamp ];
		}
		$this->assertSame( [
			[ Constants::ACHV_KEY_SIGN_UP, '20200301000000' ],
			[ Constants::ACHV_KEY_EDIT_PAGE, '20200302000000' ],
			[ Constants::ACHV_KEY_EDIT_PAGE, '20200303000000' ],
			[ Constants::ACHV_KEY_ANNIVERSARY, '20210301000000' ],
			[ Constants::ACHV_KEY_ANNIVERSARY, '20220301000000' ],
		], $actual );
		$this->expectOutputRegex( '/Moved 5 achievements/' );
	}

	public function testFixFromMergedAccount() {
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [] );
		ConvertibleTimestamp::setFakeTime( '20200301000000' );
		$user = $this->getMutableTestUser()->getUser();
		// The creation of an older account merged into this user
		$logEntry = new ManualLogEntry( 'newusers', 'create' );
		$logEntry->setPerformer( $user );
		$logEntry->setTarget( $user->getUserPage() );
		$logEntry->setTimestamp( '20190101000000' );
		$logEntry->setParameters( [ '4::userid' => $user->getId() + 1000 ] );
		$logEntry->insert();

		$this->registerAchievements();
		ConvertibleTimestamp::setFakeTime( '20230101000000' );
		$manager = $this->getServiceContainer()->getService( 'AchievementBadgesAchievementManager' );
		$manager->award( Constants::ACHV_KEY_SIGN_UP, $user );
		$manager->awardForStats( Constants::ACHV_KEY_ANNIVERSARY, $user, 2 );
		ConvertibleTimestamp::setFakeTime( false );

		$this->maintenance->execute();

		$actual = [];
		foreach ( $this->getTimestamps( $user ) as $row ) {
			$actual[] = [ $row->log_action, $row->log_timestamp ];
		}
		$this->assertSame( [
			[ Constants::ACHV_KEY_SIGN_UP, '20190101000000' ],
			[ Constants::ACHV_KEY_ANNIVERSARY, '20200101000000' ],
			[ Constants::ACHV_KEY_ANNIVERSARY, '20210101000000' ],
		], $actual );
		$this->expectOutputRegex( '/Moved 3 achievements/' );
	}

	public function testDryRunChangesNothing() {
		$user = $this->makeUserWithLateAchievements();

		$this->maintenance->loadWithArgv( [ '--dry-run' ] );
		$this->maintenance->execute();

		foreach ( $this->getTimestamps( $user ) as $row ) {
			$this->assertSame( '20230101000000', $row->log_timestamp );
		}
		$this->expectOutputRegex( '/5 achievements would be moved/' );
	}
}
