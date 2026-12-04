<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use MediaWiki\Extension\AchievementBadges\Achievement;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Extension\AchievementBadges\Hooks\HookRunner;
use MediaWiki\Extension\AchievementBadges\Special\SpecialAchievements;
use MediaWiki\MainConfigNames;
use MediaWiki\Request\FauxRequest;
use MWException;
use SpecialPageTestBase;
use User;
use UserNotLoggedIn;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group AchievementBadges
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\Special\SpecialAchievements
 */
class SpecialAchievementsTest extends SpecialPageTestBase {

	/**
	 * @inheritDoc
	 */
	protected function newSpecialPage() {
		$services = $this->getServiceContainer();
		return new SpecialAchievements(
			$services->getService( 'AchievementBadgesAchievementStatistics' ),
			$this->createMock( HookRunner::class ),
			$services->getConnectionProvider(),
			$services->getUserFactory()
		);
	}

	/** @return array */
	public static function provideExecutionVariables() {
		$whenBeta = true;
		$whenNotBeta = false;

		$anon = null;
		$loggedInUser = false;
		$viewerEnablingTheFeature = true;
		$viewerNotEnablingTheFeature = $loggedInUser;

		$queriesThemselves = null;
		$queriesOtherUser = true;
		$queriesOtherDisablingUser = false;
		$queriesOtherEnablingUser = $queriesOtherUser;

		$isOk = 'achievements-summary';
		return [
			'An anonymous user should not see Special:Achievements' => [
				$whenNotBeta, $anon, $queriesThemselves, $isOk,
			],
			'An anonymous user should not see Special:Achievements for other' => [
				$whenNotBeta, $anon, $queriesOtherUser, $isOk,
			],
			'A registered user should see Special:Achievements' => [
				$whenNotBeta, $loggedInUser, $queriesThemselves, $isOk,
			],
			'A registered user should see Special:Achievements for other' => [
				$whenNotBeta, $loggedInUser, $queriesOtherUser, $isOk,
			],
			// Below tests are worth on the beta period of AchievementBadges extension itself.
			'An anonymous user should not see Special:Achievements during beta period' => [
				$whenBeta, $anon, $queriesThemselves, UserNotLoggedIn::class,
			],
			'If the target user does not enable AB, no one should see the list' => [
				$whenBeta, $anon, $queriesOtherDisablingUser, 'achievementbadges-target-not-disabled-ab',
			],
			'If the target user enables AB, everyone should see the list' => [
				$whenBeta, $anon, $queriesOtherEnablingUser, $isOk,
			],
			'A registered user should not see Special:Achievements during beta period if not enabled it' => [
				$whenBeta, $viewerNotEnablingTheFeature, $queriesThemselves, 'achievementbadges-disabled',
			],
			'If the target user does not enable AB, no one should see the list' => [
				$whenBeta, $viewerNotEnablingTheFeature, $queriesOtherUser, 'achievementbadges-target-not-disabled-ab',
			],
			'If the target user enables AB, everyone should see the list' => [
				$whenBeta, $viewerNotEnablingTheFeature, $queriesOtherUser, $isOk,
			],
			'A user who enables AB should see achievements on Special:Achievements during beta period' => [
				$whenBeta, $viewerEnablingTheFeature, $queriesThemselves, $isOk,
			],
			'If the target user does not enable AB, no one should see the list' => [
				$whenBeta, $viewerEnablingTheFeature, $queriesOtherUser, 'achievementbadges-target-not-disabled-ab',
			],
			'If the target user enables AB, everyone should see the list' => [
				$whenBeta, $viewerEnablingTheFeature, $queriesOtherUser, $isOk,
			],
		];
	}

	/**
	 * @dataProvider provideExecutionVariables
	 *
	 * @param bool $isBetaEnabled
	 * @param bool|null $viewerIsEnabledBeta
	 * @param bool|null $queriesAbout
	 * @param string|MWException $expected
	 */
	public function testDisabledMsg(
		$isBetaEnabled,
		$viewerIsEnabledBeta,
		$queriesAbout,
		$expected
	) {
		$this->overrideConfigValues( [
			Constants::CONFIG_KEY_ACHIEVEMENTS => [],
			Constants::CONFIG_KEY_ENABLE_BETA_FEATURE => $isBetaEnabled,
		] );
		$optionManager = $this->getServiceContainer()->getUserOptionsManager();

		if ( $viewerIsEnabledBeta === null ) {
			$viewer = null;
		} else {
			$viewer = new User();
			$viewer->setName( 'viewer' );
			$viewer->addToDatabase();
			$optionManager->setOption( $viewer, Constants::PREF_KEY_ACHIEVEMENT_ENABLE,
				$viewerIsEnabledBeta ? '1' : '0' );
			$viewer->saveSettings();
		}

		if ( $queriesAbout === null ) {
			$subpage = '';
		} else {
			$otherUser = new User();
			$otherUser->setName( 'otherUser' );
			$otherUser->addToDatabase();
			$optionManager->setOption( $otherUser, Constants::PREF_KEY_ACHIEVEMENT_ENABLE, $queriesAbout ? '1' : '0' );
			$otherUser->saveSettings();
			$subpage = $otherUser->getName();
		}

		if ( $expected === UserNotLoggedIn::class ) {
			$this->expectException( $expected );
			[ $html, ] = $this->executeSpecialPage( $subpage, null, 'qqx', $viewer );
		} else {
			[ $html, ] = $this->executeSpecialPage( $subpage, null, 'qqx', $viewer );
			$this->assertStringContainsString( $expected, $html );
		}
	}

	public function testDisplayHint() {
		$this->overrideConfigValue( Constants::CONFIG_KEY_ENABLE_BETA_FEATURE, false );
		$user = new User();
		$user->setId( 1 );
		$user->setName( 'DisplayHintUser' );
		$optionManager = $this->getServiceContainer()->getUserOptionsManager();
		$optionManager->setOption( $user, Constants::PREF_KEY_ACHIEVEMENT_ENABLE, '1' );
		$user->addToDatabase();

		[ $html, ] = $this->executeSpecialPage( '', null, 'qqx', $user );
		$this->assertStringContainsString( 'achievementbadges-achievement-hint-long-user-page', $html,
			'A user can see a hint for not earning achievement' );
		$this->assertStringNotContainsString( 'achievement-icon-long-user-page', $html,
			'The badge of a not earned achievement should be hidden' );
		$this->assertStringContainsString( 'achievement-icon-hidden', $html,
			'A question mark should be shown instead' );
	}

	public function testStatsAchievement() {
		$key = 'special-test';
		$this->overrideConfigValues( [
			Constants::CONFIG_KEY_ENABLE_BETA_FEATURE => false,
			Constants::CONFIG_KEY_ACHIEVEMENTS => [
				$key => [
					'type' => 'stats',
					'thresholds' => [ 1, 10, 100 ],
				],
			],
		] );
		$user = $this->getTestUser()->getUser();
		$info = [ 'key' => $key, 'user' => $user, 'stats' => 1 ];

		Achievement::sendStats( $info );
		[ $html, ] = $this->executeSpecialPage( '', null, 'qqx', $user );
		$this->assertStringContainsString( 'achievementbadges-achievement-description-special-test-0', $html,
			'Achieved achievement should be shown on Special:Achievements' );

		$info['stats'] = 15;
		Achievement::sendStats( $info );
		[ $html, ] = $this->executeSpecialPage( '', null, 'qqx', $user );
		$this->assertStringContainsString( 'achievementbadges-achievement-description-special-test-0', $html,
			'Achieved achievement should be shown on Special:Achievements' );
		$this->assertStringContainsString( 'achievementbadges-achievement-description-special-test-1', $html,
			'Achieved achievement should be shown on Special:Achievements' );
	}

	public function testEarnedPercentage() {
		$key = 'special-test';
		$this->overrideConfigValues( [
			Constants::CONFIG_KEY_ENABLE_BETA_FEATURE => false,
			Constants::CONFIG_KEY_ACHIEVEMENTS => [
				$key => [ 'type' => 'stats', 'thresholds' => [ 1, 10 ] ],
			],
			MainConfigNames::MiserMode => false,
		] );
		$user = $this->getTestUser()->getUser();
		Achievement::sendStats( [ 'key' => $key, 'user' => $user, 'stats' => 1 ] );

		[ $html, ] = $this->executeSpecialPage( '', null, 'qqx', $user );
		$this->assertStringContainsString( '(achievementbadges-earned-percentage: 100)', $html,
			'The earned achievement shows its share' );
		$this->assertStringContainsString( '(achievementbadges-earned-percentage: 0)', $html,
			'A level nobody earned shows 0%' );
	}

	public static function provideBetaNotice() {
		return [
			'The beta notice is shown during the beta period' => [ true, true ],
			'The beta notice is not shown without the beta period' => [ false, false ],
		];
	}

	/**
	 * @dataProvider provideBetaNotice
	 * @param bool $isBetaEnabled
	 * @param bool $expected
	 */
	public function testBetaNotice( $isBetaEnabled, $expected ) {
		$this->overrideConfigValues( [
			Constants::CONFIG_KEY_ACHIEVEMENTS => [],
			Constants::CONFIG_KEY_ENABLE_BETA_FEATURE => $isBetaEnabled,
		] );
		$viewer = $this->getTestUser()->getUser();
		$this->getServiceContainer()->getUserOptionsManager()
			->setOption( $viewer, Constants::PREF_KEY_ACHIEVEMENT_ENABLE, '1' );
		$viewer->saveSettings();

		[ $html, ] = $this->executeSpecialPage( '', null, 'qqx', $viewer );
		$this->assertStringContainsString( '(achievements-summary)', $html );
		if ( $expected ) {
			$this->assertStringContainsString( '(achievementbadges-beta-notice)', $html );
		} else {
			$this->assertStringNotContainsString( '(achievementbadges-beta-notice)', $html );
		}
	}

	public function testTimeline() {
		$key = 'special-test';
		$this->overrideConfigValues( [
			Constants::CONFIG_KEY_ENABLE_BETA_FEATURE => false,
			Constants::CONFIG_KEY_ACHIEVEMENTS => [
				$key => [ 'type' => 'stats', 'thresholds' => [ 1, 10, 100 ] ],
			],
		] );
		$user = $this->getTestUser()->getUser();
		ConvertibleTimestamp::setFakeTime( '20240601000000' );
		Achievement::sendStats( [ 'key' => $key, 'user' => $user, 'stats' => 1 ] );
		ConvertibleTimestamp::setFakeTime( '20250601000000' );
		Achievement::sendStats( [ 'key' => $key, 'user' => $user, 'stats' => 10 ] );
		ConvertibleTimestamp::setFakeTime( false );

		[ $html, ] = $this->executeSpecialPage( '', new FauxRequest( [ 'view' => 'type' ] ), 'qqx', $user );
		$this->assertStringContainsString( '(achievementbadges-view-timeline)', $html,
			'The list by type links to the timeline' );
		$this->assertStringNotContainsString( 'achievement-timeline-line', $html );

		[ $html, ] = $this->executeSpecialPage( '', null, 'qqx', $user );
		$this->assertStringContainsString( 'achievement-timeline-line', $html, 'The timeline is the default' );
		$year2025 = strpos( $html, '(achievementbadges-timeline-year: 2025)' );
		$year2024 = strpos( $html, '(achievementbadges-timeline-year: 2024)' );
		$this->assertNotFalse( $year2025 );
		$this->assertNotFalse( $year2024 );
		$this->assertLessThan( $year2024, $year2025, 'Newer years come first' );
		$this->assertLessThan(
			strpos( $html, 'achievementbadges-achievement-description-special-test-0' ),
			strpos( $html, 'achievementbadges-achievement-description-special-test-1' ),
			'Newer achievements come first'
		);
		$this->assertStringContainsString( 'href="#achievements-not-earning"', $html,
			'The year list links to the achievements not earned yet' );
		$this->assertStringContainsString( 'id="achievements-not-earning"', $html );
	}
}
