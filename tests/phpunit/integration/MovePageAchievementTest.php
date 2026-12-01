<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\AchievementBadges\Achievement;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;

/**
 * @group AchievementBadges
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\HookHandler\AchievementRegister
 */
class MovePageAchievementTest extends MediaWikiIntegrationTestCase {

	/** @inheritDoc */
	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_MOVE_PAGE => [
				'type' => 'instant',
			],
		] );
	}

	private function countEarned( User $user ): int {
		$dbr = $this->getServiceContainer()->getConnectionProvider()->getReplicaDatabase();
		$query = Achievement::getQueryInfo( $dbr );
		$query['conds'] = array_merge( $query['conds'], [
			'log_action' => Constants::ACHV_KEY_MOVE_PAGE,
			'log_actor' => $user->getActorId(),
		] );
		return $dbr->newSelectQueryBuilder()
			->queryInfo( $query )
			->caller( __METHOD__ )
			->fetchRowCount();
	}

	private function move( User $user, string $from, string $to ): void {
		$status = $this->getServiceContainer()->getMovePageFactory()
			->newMovePage( Title::newFromText( $from ), Title::newFromText( $to ) )
			->move( $user, 'test', true );
		$this->assertStatusGood( $status );
		DeferredUpdates::doUpdates();
	}

	public function testMovingAPageIsAchieved() {
		$user = $this->getMutableTestUser()->getUser();
		$this->editPage( 'Move test 1', 'lorem' );
		$this->editPage( 'Move test 2', 'lorem' );

		$this->move( $user, 'Move test 1', 'Move test 1 moved' );
		$this->assertSame( 1, $this->countEarned( $user ) );

		$this->move( $user, 'Move test 2', 'Move test 2 moved' );
		$this->assertSame( 1, $this->countEarned( $user ), 'The achievement is given only once' );
	}

	public function testEditingIsNotAchieved() {
		$user = $this->getMutableTestUser()->getUser();

		$this->editPage( 'Edit without move test', 'lorem', '', NS_MAIN, $user );
		DeferredUpdates::doUpdates();
		$this->assertSame( 0, $this->countEarned( $user ) );
	}
}
