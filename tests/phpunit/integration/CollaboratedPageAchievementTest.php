<?php

namespace MediaWiki\Extension\AchievementBadges\Tests\Integration;

use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\AchievementBadges\Backfill\CollaboratedPageFinder;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Extension\AchievementBadges\HookHandler\AchievementRegister;
use MediaWiki\Extension\AchievementBadges\Maintenance\BackfillAchievements;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group AchievementBadges
 * @group Database
 *
 * @covers \MediaWiki\Extension\AchievementBadges\HookHandler\AchievementRegister
 * @covers \MediaWiki\Extension\AchievementBadges\CollaboratorLookup
 * @covers \MediaWiki\Extension\AchievementBadges\Maintenance\BackfillAchievements
 * @covers \MediaWiki\Extension\AchievementBadges\AchievementBackfiller
 * @covers \MediaWiki\Extension\AchievementBadges\Backfill\CollaboratedPageFinder
 */
class CollaboratedPageAchievementTest extends MediaWikiIntegrationTestCase {
	use TempUserTestTrait;

	/** @inheritDoc */
	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( Constants::CONFIG_KEY_ACHIEVEMENTS, [
			Constants::ACHV_KEY_COLLABORATED_PAGE => [
				'type' => 'stats',
				'backfill' => CollaboratedPageFinder::SPEC,
				'thresholds' => [ 1, 2, 3 ],
			],
		] );
	}

	/**
	 * @param User $user
	 * @return string[] Timestamps of the earned levels
	 */
	private function getEarned( User $user ): array {
		return $this->getDb()->newSelectQueryBuilder()
			->select( 'log_timestamp' )
			->from( 'logging' )
			->where( [
				'log_type' => Constants::LOG_TYPE,
				'log_action' => Constants::ACHV_KEY_COLLABORATED_PAGE,
				'log_actor' => $user->getActorId(),
			] )
			->orderBy( 'log_id' )
			->caller( __METHOD__ )
			->fetchFieldValues();
	}

	private int $time = 0;

	private function edit( string $page, User $user, string $text = '' ): int {
		$this->time++;
		ConvertibleTimestamp::setFakeTime( 1700000000 + $this->time * 86400 );
		$status = $this->editPage(
			Title::makeTitle( NS_MAIN, $page ),
			$text ?: "Edit {$this->time}",
			'',
			NS_MAIN,
			$user
		);
		$this->assertStatusGood( $status );
		return $status->getNewRevision()->getId();
	}

	private function timestampOfEdit( int $n ): string {
		return ConvertibleTimestamp::convert( TS_MW, 1700000000 + $n * 86400 );
	}

	private function visit( User $user ): void {
		$this->time++;
		ConvertibleTimestamp::setFakeTime( 1700000000 + $this->time * 86400 );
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

	public function testLevelsAreRecordedWhenOthersEdited() {
		$creator = $this->getMutableTestUser()->getUser();
		$this->edit( 'Collaborated A', $creator );
		$this->edit( 'Collaborated B', $creator );
		$others = [
			$this->getMutableTestUser()->getUser(),
			$this->getMutableTestUser()->getUser(),
			$this->getMutableTestUser()->getUser(),
		];

		// Edits of the creator and other edits of the same user do not add up
		$this->edit( 'Collaborated A', $creator );
		$this->edit( 'Collaborated A', $others[0] );
		$this->edit( 'Collaborated A', $others[0] );
		$this->visit( $creator );
		$this->assertSame( [ $this->timestampOfEdit( 4 ) ], $this->getEarned( $creator ) );

		// Others on different pages do not add up either: one page counts
		$this->edit( 'Collaborated B', $others[1] );
		$this->edit( 'Collaborated B', $others[2] );
		$this->visit( $creator );
		$this->assertSame(
			[ $this->timestampOfEdit( 4 ), $this->timestampOfEdit( 8 ) ],
			$this->getEarned( $creator )
		);

		$this->edit( 'Collaborated A', $others[1] );
		$this->edit( 'Collaborated A', $others[2] );
		$this->visit( $creator );
		$this->assertSame(
			[ $this->timestampOfEdit( 4 ), $this->timestampOfEdit( 8 ), $this->timestampOfEdit( 11 ) ],
			$this->getEarned( $creator )
		);
	}

	public function testBotsTemporaryAccountsAndRevertsDoNotCount() {
		$this->enableAutoCreateTempUser();
		$creator = $this->getMutableTestUser()->getUser();
		$this->edit( 'Collaborated C', $creator, 'Original' );

		$bot = $this->getMutableTestUser( [ 'bot' ] )->getUser();
		$this->edit( 'Collaborated C', $bot );
		$temp = $this->getServiceContainer()->getTempUserCreator()
			->create( null, new FauxRequest() )->getUser();
		$this->edit( 'Collaborated C', $temp );

		// A vandal and the user who reverts the vandal, who has the autopatrol right so
		// that the reverted edit is marked at once
		$vandal = $this->getMutableTestUser()->getUser();
		$this->edit( 'Collaborated C', $vandal, 'Vandalism' );
		$reverter = $this->getTestSysop()->getUser();
		$this->edit( 'Collaborated C', $reverter, 'Original' );
		DeferredUpdates::doUpdates();
		$this->runJobs();

		$this->visit( $creator );
		$this->assertSame( [], $this->getEarned( $creator ) );
	}

	public function testRedirectsAndPagesOfOthersDoNotCount() {
		$creator = $this->getMutableTestUser()->getUser();
		$other = $this->getMutableTestUser()->getUser();
		$this->edit( 'Collaborated D', $creator, '#REDIRECT [[Collaborated E]]' );
		$this->edit( 'Collaborated D', $other, '#REDIRECT [[Collaborated F]]' );
		$this->edit( 'Collaborated G', $other );
		$this->edit( 'Collaborated G', $creator );

		$this->visit( $creator );
		$this->assertSame( [], $this->getEarned( $creator ) );
	}

	public function testBackfill() {
		$creator = $this->getMutableTestUser()->getUser();
		$this->edit( 'Collaborated H', $creator );
		$this->edit( 'Collaborated H', $this->getMutableTestUser()->getUser() );
		$this->edit( 'Collaborated H', $this->getMutableTestUser()->getUser() );
		ConvertibleTimestamp::setFakeTime( false );

		$maintenance = new BackfillAchievements();
		$maintenance->setConfig( $this->getServiceContainer()->getMainConfig() );
		$this->expectOutputRegex( '/Gave 2 achievements.*Gave 0 achievements/s' );
		$maintenance->execute();
		$this->assertSame(
			[ $this->timestampOfEdit( 2 ), $this->timestampOfEdit( 3 ) ],
			$this->getEarned( $creator )
		);
		$maintenance->execute();
		$this->assertCount( 2, $this->getEarned( $creator ) );
	}
}
