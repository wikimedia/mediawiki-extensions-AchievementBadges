<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\AchievementBadges\Achievement;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Extension\AchievementBadges\HookHandler\AchievementRegister;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group AchievementBadges
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\HookHandler\AchievementRegister
 */
class ComeBackAchievementTest extends MediaWikiIntegrationTestCase {

	private const DAY = 86400;

	/** @inheritDoc */
	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_COME_BACK => [
				'type' => 'instant',
			],
		] );
	}

	private function countEarned( User $user ): int {
		$dbr = $this->getServiceContainer()->getConnectionProvider()->getReplicaDatabase();
		$query = Achievement::getQueryInfo( $dbr );
		$query['conds'] = array_merge( $query['conds'], [
			'log_action' => Constants::ACHV_KEY_COME_BACK,
			'log_actor' => $user->getActorId(),
		] );
		return $dbr->newSelectQueryBuilder()
			->queryInfo( $query )
			->caller( __METHOD__ )
			->fetchRowCount();
	}

	private function editAt( User $user, int $time ): void {
		ConvertibleTimestamp::setFakeTime( $time );
		$this->editPage(
			Title::makeTitle( NS_MAIN, 'ComeBackAchievementTest' ),
			"Edit at $time",
			'',
			NS_MAIN,
			$user
		);
		$this->getServiceContainer()->getUserEditTracker()->clearUserEditCache( $user );
	}

	private function visitAt( User $user, int $time ): void {
		ConvertibleTimestamp::setFakeTime( $time );
		$context = new RequestContext();
		$context->setRequest( new FauxRequest() );
		$context->setUser( $user );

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
		$handler->onBeforePageDisplay( $context->getOutput(), $context->getSkin() );
		DeferredUpdates::doUpdates();
	}

	public function testComingBackAfterSixMonthsIsAchieved() {
		$user = $this->getMutableTestUser()->getUser();
		$start = (int)ConvertibleTimestamp::convert( TS_UNIX, '20250101000000' );
		$this->editAt( $user, $start );

		$this->visitAt( $user, $start + 182 * self::DAY );
		$this->assertSame( 0, $this->countEarned( $user ), 'Less than six months away' );

		$this->visitAt( $user, $start + 184 * self::DAY );
		$this->assertSame( 1, $this->countEarned( $user ) );

		$this->editAt( $user, $start + 185 * self::DAY );
		$this->visitAt( $user, $start + 400 * self::DAY );
		$this->assertSame( 1, $this->countEarned( $user ), 'The achievement is given only once' );
	}

	public function testUserWithoutEditsIsNotAchieved() {
		$user = $this->getMutableTestUser()->getUser();
		$this->visitAt( $user, (int)ConvertibleTimestamp::convert( TS_UNIX, '20300101000000' ) );
		$this->assertSame( 0, $this->countEarned( $user ) );
	}

	public function testRecentEditorIsNotAchieved() {
		$user = $this->getMutableTestUser()->getUser();
		$start = (int)ConvertibleTimestamp::convert( TS_UNIX, '20250101000000' );
		$this->editAt( $user, $start );
		$this->editAt( $user, $start + 150 * self::DAY );
		$this->visitAt( $user, $start + 200 * self::DAY );
		$this->assertSame( 0, $this->countEarned( $user ) );
	}
}
