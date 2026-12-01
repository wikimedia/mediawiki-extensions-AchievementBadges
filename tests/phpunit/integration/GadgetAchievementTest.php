<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\AchievementBadges\Achievement;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\MainConfigNames;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;

/**
 * @group AchievementBadges
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\HookHandler\AchievementRegister
 */
class GadgetAchievementTest extends MediaWikiIntegrationTestCase {

	/** @inheritDoc */
	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_ENABLE_GADGET => [
				'type' => 'instant',
			],
		] );
	}

	private function countEarned( User $user ): int {
		$dbr = $this->getServiceContainer()->getConnectionProvider()->getReplicaDatabase();
		$query = Achievement::getQueryInfo( $dbr );
		$query['conds'] = array_merge( $query['conds'], [
			'log_action' => Constants::ACHV_KEY_ENABLE_GADGET,
			'log_actor' => $user->getActorId(),
		] );
		return $dbr->newSelectQueryBuilder()
			->queryInfo( $query )
			->caller( __METHOD__ )
			->fetchRowCount();
	}

	private function setOption( User $user, string $option, string $value ): void {
		$userOptionsManager = $this->getServiceContainer()->getUserOptionsManager();
		$userOptionsManager->setOption( $user, $option, $value );
		$userOptionsManager->saveOptions( $user );
		DeferredUpdates::doUpdates();
	}

	public function testTurningOnGadgetIsAchieved() {
		$user = $this->getMutableTestUser()->getUser();

		$this->setOption( $user, 'gadget-foo', '1' );
		$this->assertSame( 1, $this->countEarned( $user ) );

		$this->setOption( $user, 'gadget-bar', '1' );
		$this->assertSame( 1, $this->countEarned( $user ), 'The achievement is given only once' );
	}

	public function testTurningOffGadgetIsNotAchieved() {
		$user = $this->getMutableTestUser()->getUser();

		$this->setOption( $user, 'gadget-foo', '0' );
		$this->assertSame( 0, $this->countEarned( $user ) );
	}

	public function testOtherOptionIsNotAchieved() {
		$user = $this->getMutableTestUser()->getUser();

		$this->setOption( $user, 'gadgetfoo', '1' );
		$this->assertSame( 0, $this->countEarned( $user ) );
	}

	public function testGadgetOnByDefaultIsNotAchieved() {
		$this->overrideConfigValue( MainConfigNames::DefaultUserOptions, [ 'gadget-foo' => 1 ] +
			$this->getServiceContainer()->getMainConfig()->get( MainConfigNames::DefaultUserOptions ) );
		$user = $this->getMutableTestUser()->getUser();

		$this->setOption( $user, 'gadget-foo', '1' );
		$this->assertSame( 0, $this->countEarned( $user ) );

		$this->setOption( $user, 'gadget-foo', '0' );
		$this->setOption( $user, 'gadget-foo', '1' );
		$this->assertSame( 1, $this->countEarned( $user ), 'Turning it back on is achieved' );
	}
}
