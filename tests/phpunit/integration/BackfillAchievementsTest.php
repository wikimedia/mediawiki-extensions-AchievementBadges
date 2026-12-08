<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use ManualLogEntry;
use MediaWiki\Extension\AchievementBadges\Backfill\AnniversaryFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\ComeBackFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\CreatedPagesFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\EditCountFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\EditSizeFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\FirstLogEntryFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\LongUserPageFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\SignUpFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\ThanksReceivedFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\WeekdayEditFinder;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Extension\AchievementBadges\Maintenance\BackfillAchievements;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group AchievementBadges
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\Maintenance\BackfillAchievements
 * @covers \MediaWiki\Extension\AchievementBadges\AchievementBackfiller
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\AnniversaryFinder
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\BackfillQueries
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\ComeBackFinder
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\CreatedPagesFinder
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\EditCountFinder
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\EditSizeFinder
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\FirstLogEntryFinder
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\LongUserPageFinder
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\SignUpFinder
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\ThanksReceivedFinder
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\WeekdayEditFinder
 * @covers \MediaWiki\Extension\AchievementBadges\AchievementManager
 */
class BackfillAchievementsTest extends MaintenanceBaseTestCase {

	/** @inheritDoc */
	protected function getMaintenanceClass() {
		return BackfillAchievements::class;
	}

	private function getEarned( User $user ): array {
		$rows = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'log_action', 'log_timestamp' ] )
			->from( 'logging' )
			->join( 'actor', null, 'actor_id = log_actor' )
			->where( [ 'log_type' => Constants::LOG_TYPE, 'actor_user' => $user->getId() ] )
			->orderBy( 'log_id' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$earned = [];
		foreach ( $rows as $row ) {
			$earned[$row->log_action] = $row->log_timestamp;
		}
		return $earned;
	}

	private function makeUserWithPast(): User {
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [] );
		$user = $this->getMutableTestUser()->getUser();
		ConvertibleTimestamp::setFakeTime( '20200101000000' );
		$this->editPage( 'Backfill test', 'lorem', '', NS_MAIN, $user );
		ConvertibleTimestamp::setFakeTime( '20200201000000' );
		$this->editPage( 'Backfill test', 'ipsum', '', NS_MAIN, $user );
		// Away for more than six months
		ConvertibleTimestamp::setFakeTime( '20201001000000' );
		$this->editPage( 'Backfill test', 'dolor', '', NS_MAIN, $user );
		ConvertibleTimestamp::setFakeTime( '20201101000000' );
		$status = $this->getServiceContainer()->getMovePageFactory()
			->newMovePage( Title::newFromText( 'Backfill test' ), Title::newFromText( 'Backfill test 2' ) )
			->move( $user, 'test', true );
		$this->assertStatusGood( $status );
		ConvertibleTimestamp::setFakeTime( false );

		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_MOVE_PAGE => [
				'type' => 'instant',
				'backfill' => FirstLogEntryFinder::spec( 'move' ),
			],
			Constants::ACHV_KEY_COME_BACK => [ 'type' => 'instant', 'backfill' => ComeBackFinder::SPEC ],
		] );
		return $user;
	}

	private function getEarnedLevels( User $user ): array {
		$rows = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'log_action', 'log_timestamp' ] )
			->from( 'logging' )
			->join( 'actor', null, 'actor_id = log_actor' )
			->where( [ 'log_type' => Constants::LOG_TYPE, 'actor_user' => $user->getId() ] )
			->orderBy( [ 'log_action', 'log_timestamp' ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$earned = [];
		foreach ( $rows as $row ) {
			$earned[] = "{$row->log_action} {$row->log_timestamp}";
		}
		return $earned;
	}

	private function registerAllAchievements(): void {
		$achievements = [
			Constants::ACHV_KEY_SIGN_UP => [ 'type' => 'instant', 'backfill' => SignUpFinder::SPEC ],
			Constants::ACHV_KEY_ANNIVERSARY => [
				'type' => 'stats',
				'thresholds' => [ 1, 2 ],
				'backfill' => AnniversaryFinder::SPEC,
			],
			Constants::ACHV_KEY_EDIT_PAGE => [
				'type' => 'stats',
				'thresholds' => [ 1, 3 ],
				'backfill' => EditCountFinder::SPEC,
			],
			Constants::ACHV_KEY_CREATE_PAGE => [
				'type' => 'stats',
				'thresholds' => [ 1, 2 ],
				'backfill' => CreatedPagesFinder::SPEC,
			],
			Constants::ACHV_KEY_EDIT_SIZE => [
				'type' => 'stats',
				'thresholds' => [ 1000, 5000 ],
				'backfill' => EditSizeFinder::SPEC,
			],
			Constants::ACHV_KEY_LONG_USER_PAGE => [ 'type' => 'instant', 'backfill' => LongUserPageFinder::SPEC ],
			Constants::ACHV_KEY_THANKS => [ 'type' => 'instant', 'backfill' => FirstLogEntryFinder::spec( 'thanks' ) ],
			Constants::ACHV_KEY_BE_THANKED => [ 'type' => 'instant', 'backfill' => ThanksReceivedFinder::SPEC ],
		];
		foreach ( Constants::ACHV_KEYS_CONTRIBS as $day => $key ) {
			$achievements[$key] = [ 'type' => 'instant', 'backfill' => WeekdayEditFinder::spec( $day ) ];
		}
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, $achievements );
	}

	/**
	 * @return User[] The user who did everything, and the user who thanked them
	 */
	private function makeUsersWithEdits(): array {
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [] );
		$this->overrideConfigValue( 'Localtimezone', 'UTC' );
		// A Tuesday
		ConvertibleTimestamp::setFakeTime( '20190101000000' );
		$user = $this->getMutableTestUser()->getUser();
		$thanker = $this->getMutableTestUser()->getUser();
		$this->editPage( 'Backfill page', str_repeat( 'a', 1200 ), '', NS_MAIN, $user );
		ConvertibleTimestamp::setFakeTime( '20190102000000' );
		$this->editPage( $user->getUserPage(), str_repeat( 'b', 600 ), '', NS_MAIN, $user );
		ConvertibleTimestamp::setFakeTime( '20190102010000' );
		$this->editPage( 'Backfill page', str_repeat( 'a', 1300 ), '', NS_MAIN, $user );
		// A revert on Thursday does not count
		ConvertibleTimestamp::setFakeTime( '20190103000000' );
		$this->editPage( 'Backfill page', str_repeat( 'a', 1200 ), '', NS_MAIN, $user );

		ConvertibleTimestamp::setFakeTime( '20190104000000' );
		$logEntry = new ManualLogEntry( 'thanks', 'thank' );
		$logEntry->setPerformer( $thanker );
		$logEntry->setTarget( $user->getUserPage() );
		$logEntry->insert();

		// The script runs on a later day
		ConvertibleTimestamp::setFakeTime( '20200601000000' );
		$this->registerAllAchievements();
		return [ $user, $thanker ];
	}

	public function testBackfillOnlyGivenKeys() {
		[ $user ] = $this->makeUsersWithEdits();

		$this->maintenance->setOption( 'key', [
			Constants::ACHV_KEY_LONG_USER_PAGE,
			Constants::ACHV_KEY_EDIT_SIZE,
		] );
		$this->maintenance->execute();
		$this->assertSame( [
			'edit-size 20190101000000',
			'long-user-page 20190102000000',
		], $this->getEarnedLevels( $user ) );
	}

	public function testBackfillAll() {
		[ $user, $thanker ] = $this->makeUsersWithEdits();

		$this->maintenance->execute();
		$this->assertSame( [
			'anniversary 20200101000000',
			'be-thanked 20190104000000',
			'contribs-wednesday 20190102000000',
			'create-page 20190101000000',
			'create-page 20190102000000',
			'edit-page 20190101000000',
			'edit-page 20190102010000',
			'edit-size 20190101000000',
			'long-user-page 20190102000000',
			'sign-up 20190101000000',
		], $this->getEarnedLevels( $user ) );
		$this->assertContains( 'thanks 20190104000000', $this->getEarnedLevels( $thanker ) );

		$notifications = $this->getDb()->newSelectQueryBuilder()
			->select( '1' )
			->from( 'echo_event' )
			->where( [ 'event_type' => Constants::EVENT_KEY_EARN ] )
			->caller( __METHOD__ )
			->fetchRowCount();
		$this->assertSame( 0, $notifications );
	}

	public function testBackfillOnlyMissingLevels() {
		[ $user ] = $this->makeUsersWithEdits();
		$manager = $this->getServiceContainer()->getService( 'AchievementBadgesAchievementManager' );
		$manager->awardForStats( Constants::ACHV_KEY_EDIT_PAGE, $user, 1, null, false );

		$this->maintenance->execute();
		$earned = $this->getEarnedLevels( $user );
		$this->assertContains( 'edit-page 20200601000000', $earned );
		$this->assertContains( 'edit-page 20190102010000', $earned );
		$this->assertNotContains( 'edit-page 20190101000000', $earned );
		ConvertibleTimestamp::setFakeTime( false );
	}

	public function testBackfill() {
		$user = $this->makeUserWithPast();

		$this->maintenance->execute();
		$this->assertSame( [
			Constants::ACHV_KEY_MOVE_PAGE => '20201101000000',
			Constants::ACHV_KEY_COME_BACK => '20201001000000',
		], $this->getEarned( $user ) );

		// Running it again gives nothing more
		$this->maintenance->execute();
		$this->assertCount( 2, $this->getEarned( $user ) );
		$this->expectOutputRegex( '/Gave 2 achievements.*Gave 0 achievements/s' );
	}

	public function testDryRunGivesNothing() {
		$user = $this->makeUserWithPast();

		$this->maintenance->loadWithArgv( [ '--dry-run' ] );
		$this->maintenance->execute();
		$this->assertSame( [], $this->getEarned( $user ) );
		$this->expectOutputRegex( '/2 achievements would be given/' );
	}

	public function testSkipsInvalidUserName() {
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_MOVE_PAGE => [
				'type' => 'instant',
				'backfill' => FirstLogEntryFinder::spec( 'move' ),
			],
		] );
		// An old account whose name has a namespace prefix
		$dbw = $this->getDb();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'user' )
			->row( [
				'user_name' => 'User:Backfill invalid',
				'user_password' => '',
				'user_newpassword' => '',
				'user_email' => '',
				'user_touched' => $dbw->timestamp(),
				'user_token' => '',
			] )
			->caller( __METHOD__ )
			->execute();
		$userId = $dbw->insertId();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'actor' )
			->row( [ 'actor_user' => $userId, 'actor_name' => 'User:Backfill invalid' ] )
			->caller( __METHOD__ )
			->execute();
		$actorId = $dbw->insertId();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'logging' )
			->row( [
				'log_type' => 'move',
				'log_action' => 'move',
				'log_timestamp' => $dbw->timestamp( '20200101000000' ),
				'log_actor' => $actorId,
				'log_namespace' => NS_MAIN,
				'log_title' => 'Backfill_invalid',
				'log_comment_id' => $this->getServiceContainer()->getCommentStore()
					->createComment( $dbw, '' )->id,
				'log_params' => '',
			] )
			->caller( __METHOD__ )
			->execute();

		$this->maintenance->execute();
		$this->expectOutputRegex(
			'/User:Backfill invalid move-page: skipped, invalid user name.*Gave 0 achievements/s'
		);
	}
}
