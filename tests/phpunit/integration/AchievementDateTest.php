<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Extension\AchievementBadges\HookHandler\AchievementRegister;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group AchievementBadges
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\AchievementDateLookup
 * @covers \MediaWiki\Extension\AchievementBadges\AchievementManager
 * @covers \MediaWiki\Extension\AchievementBadges\HookHandler\AchievementRegister
 */
class AchievementDateTest extends MediaWikiIntegrationTestCase {

	private function getTimestamps( User $user, string $key ): array {
		return $this->getDb()->newSelectQueryBuilder()
			->select( 'log_timestamp' )
			->from( 'logging' )
			->join( 'actor', null, 'actor_id = log_actor' )
			->where( [
				'log_type' => Constants::LOG_TYPE,
				'log_action' => $key,
				'actor_user' => $user->getId(),
			] )
			->orderBy( 'log_id' )
			->caller( __METHOD__ )
			->fetchFieldValues();
	}

	private function editAt( User $user, string $title, string $text, string $timestamp ): void {
		ConvertibleTimestamp::setFakeTime( $timestamp );
		$this->editPage( $title, $text, '', NS_MAIN, $user );
		DeferredUpdates::doUpdates();
	}

	public function testLevelsFoundLateAreRecordedWhenTheyWereReached() {
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [] );
		$user = $this->getMutableTestUser()->getUser();
		for ( $i = 1; $i <= 10; $i++ ) {
			$this->editAt( $user, "Date test $i", 'lorem', sprintf( '202001%02d000000', $i ) );
		}

		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_EDIT_PAGE => [
				'type' => 'stats',
				'thresholds' => [ 1, 10, 100 ],
			],
			Constants::ACHV_KEY_CREATE_PAGE => [
				'type' => 'stats',
				'thresholds' => [ 1, 5, 30 ],
			],
		] );
		$this->editAt( $user, 'Date test 11', 'lorem', '20200201000000' );
		ConvertibleTimestamp::setFakeTime( false );

		$this->assertSame(
			[ '20200101000000', '20200110000000' ],
			$this->getTimestamps( $user, Constants::ACHV_KEY_EDIT_PAGE )
		);
		$this->assertSame(
			[ '20200101000000', '20200105000000' ],
			$this->getTimestamps( $user, Constants::ACHV_KEY_CREATE_PAGE )
		);
	}

	public function testSignUpFoundLateIsRecordedAtRegistration() {
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_SIGN_UP => [
				'type' => 'instant',
			],
		] );
		ConvertibleTimestamp::setFakeTime( '20200301123456' );
		$user = $this->getMutableTestUser()->getUser();
		ConvertibleTimestamp::setFakeTime( '20230101000000' );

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
		$handler->onSpecialAchievementsBeforeGetEarned( $user );
		ConvertibleTimestamp::setFakeTime( false );

		$this->assertSame(
			[ '20200301123456' ],
			$this->getTimestamps( $user, Constants::ACHV_KEY_SIGN_UP )
		);
	}
}
