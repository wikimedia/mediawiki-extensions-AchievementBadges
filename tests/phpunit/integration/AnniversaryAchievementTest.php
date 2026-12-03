<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\AchievementBadges\Achievement;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Extension\AchievementBadges\HookHandler\AchievementRegister;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group AchievementBadges
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\HookHandler\AchievementRegister
 */
class AnniversaryAchievementTest extends MediaWikiIntegrationTestCase {
	use TempUserTestTrait;

	/** @inheritDoc */
	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_ANNIVERSARY => [
				'type' => 'stats',
				'thresholds' => range( 1, 13 ),
			],
		] );
	}

	private function countEarned( User $user ): int {
		$dbr = $this->getServiceContainer()->getConnectionProvider()->getReplicaDatabase();
		$query = Achievement::getQueryInfo( $dbr );
		$query['conds'] = array_merge( $query['conds'], [
			'log_action' => Constants::ACHV_KEY_ANNIVERSARY,
			'log_actor' => $user->getActorId(),
		] );
		return $dbr->newSelectQueryBuilder()
			->queryInfo( $query )
			->caller( __METHOD__ )
			->fetchRowCount();
	}

	private function newUserRegisteredAt( string $timestamp ): User {
		ConvertibleTimestamp::setFakeTime( $timestamp );
		$user = $this->getMutableTestUser()->getUser();
		ConvertibleTimestamp::setFakeTime( false );
		return $user;
	}

	private function viewPage( User $user, FauxRequest $request, string $now ): void {
		ConvertibleTimestamp::setFakeTime( $now );
		$context = new RequestContext();
		$context->setRequest( $request );
		$context->setUser( $user );
		$out = $context->getOutput();

		$services = $this->getServiceContainer();
		$handler = new AchievementRegister(
			$services->getMainConfig(),
			$services->getService( 'AchievementBadgesAchievementManager' ),
			$services->getService( 'AchievementBadgesCollaboratorLookup' ),
			$services->getConnectionProvider(),
			$services->getRevisionStore(),
			$services->getUserEditTracker(),
			$services->getUserFactory(),
			$services->getUserOptionsLookup()
		);
		$handler->onBeforePageDisplay( $out, $context->getSkin() );
		DeferredUpdates::doUpdates();
	}

	public function testEachLevelIsRecordedAtItsAnniversary() {
		$user = $this->newUserRegisteredAt( '20200301123456' );

		$this->viewPage( $user, new FauxRequest(), '20230302000000' );

		$dbr = $this->getServiceContainer()->getConnectionProvider()->getReplicaDatabase();
		$timestamps = $dbr->newSelectQueryBuilder()
			->select( 'log_timestamp' )
			->from( 'logging' )
			->join( 'actor', null, 'actor_id = log_actor' )
			->where( [
				'log_type' => Constants::LOG_TYPE,
				'log_action' => Constants::ACHV_KEY_ANNIVERSARY,
				'actor_user' => $user->getId(),
			] )
			->orderBy( 'log_id' )
			->caller( __METHOD__ )
			->fetchFieldValues();
		$this->assertSame(
			[ '20210301123456', '20220301123456', '20230301123456' ],
			$timestamps
		);
	}

	public function testEachPassedAnniversaryIsAchieved() {
		$user = $this->newUserRegisteredAt( '20200301000000' );

		$this->viewPage( $user, new FauxRequest(), '20230302000000' );
		$this->assertSame( 3, $this->countEarned( $user ) );
	}

	public function testAnniversaryIsAchievedInALongSession() {
		$user = $this->newUserRegisteredAt( '20200301000000' );
		$request = new FauxRequest();

		$this->viewPage( $user, $request, '20210228120000' );
		$this->assertSame( 0, $this->countEarned( $user ), 'Not achieved before the anniversary' );

		$this->viewPage( $user, $request, '20210301120000' );
		$this->assertSame( 1, $this->countEarned( $user ), 'Checked again on the next day' );
	}

	public function testCheckedOnlyOnceADay() {
		$user = $this->newUserRegisteredAt( '20200301000000' );
		$request = new FauxRequest();
		$request->getSession()->set( Constants::SESSION_KEY_DAILY_CHECK, '20230302' );

		$this->viewPage( $user, $request, '20230302120000' );
		$this->assertSame( 0, $this->countEarned( $user ) );
	}

	public function testTemporaryAccountIsNotAchieved() {
		$this->enableAutoCreateTempUser();
		ConvertibleTimestamp::setFakeTime( '20200301000000' );
		$user = $this->getServiceContainer()->getTempUserCreator()
			->create( null, new FauxRequest() )->getUser();
		$user = $this->getServiceContainer()->getUserFactory()->newFromUserIdentity( $user );

		$this->viewPage( $user, new FauxRequest(), '20230302000000' );
		$this->assertSame( 0, $this->countEarned( $user ) );
	}
}
