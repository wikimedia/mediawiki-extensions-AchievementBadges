<?php

namespace MediaWiki\Extension\AchievementBadges\HookHandler;

use ApiBase;
use Config;
use DateTimeImmutable;
use DeferredUpdates;
use ExtensionRegistry;
use File;
use MediaWiki\Extension\AchievementBadges\AchievementDateLookup;
use MediaWiki\Extension\AchievementBadges\AchievementManager;
use MediaWiki\Extension\AchievementBadges\Backfill\AnniversaryFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\CollaboratedPageFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\ComeBackFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\CreatedPagesFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\EditCountFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\EditSizeFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\FirstLogEntryFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\LongUserPageFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\SignUpFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\ThanksReceivedFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\WeekdayEditFinder;
use MediaWiki\Extension\AchievementBadges\CollaboratorLookup;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\RevisionStore;
use MediaWiki\Storage\EditResult;
use MediaWiki\User\UserEditTracker;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserOptionsLookup;
use MWTimestamp;
use User;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use WikiPage;

class AchievementRegister implements
	\MediaWiki\Api\Hook\APIAfterExecuteHook,
	\MediaWiki\Auth\Hook\LocalUserCreatedHook,
	\MediaWiki\ChangeTags\Hook\ChangeTagsAfterUpdateTagsHook,
	\MediaWiki\Extension\AchievementBadges\Hooks\BeforeCreateAchievementHook,
	\MediaWiki\Extension\AchievementBadges\Hooks\SpecialAchievementsBeforeGetEarnedHook,
	\MediaWiki\Hook\PageMoveCompleteHook,
	\MediaWiki\Hook\UserEditCountUpdateHook,
	\MediaWiki\Output\Hook\BeforePageDisplayHook,
	\MediaWiki\Storage\Hook\PageSaveCompleteHook,
	\MediaWiki\User\Options\Hook\SaveUserOptionsHook,
	\MediaWiki\Upload\Hook\UploadCompleteHook,
	\MediaWiki\User\Hook\UserSaveSettingsHook
{
	private Config $config;
	private AchievementManager $achievementManager;
	private CollaboratorLookup $collaboratorLookup;
	private IConnectionProvider $dbProvider;
	private RevisionStore $revisionStore;
	private UserEditTracker $userEditTracker;
	private UserFactory $userFactory;
	private UserOptionsLookup $userOptionsLookup;
	private AchievementDateLookup $dateLookup;

	public function __construct(
		Config $config,
		AchievementManager $achievementManager,
		CollaboratorLookup $collaboratorLookup,
		IConnectionProvider $dbProvider,
		RevisionStore $revisionStore,
		UserEditTracker $userEditTracker,
		UserFactory $userFactory,
		UserOptionsLookup $userOptionsLookup
	) {
		$this->config = $config;
		$this->achievementManager = $achievementManager;
		$this->collaboratorLookup = $collaboratorLookup;
		$this->dbProvider = $dbProvider;
		$this->revisionStore = $revisionStore;
		$this->userEditTracker = $userEditTracker;
		$this->userFactory = $userFactory;
		$this->userOptionsLookup = $userOptionsLookup;
		$this->dateLookup = new AchievementDateLookup( $dbProvider );
	}

	/**
	 * @inheritDoc
	 */
	public function onBeforeCreateAchievement( array &$achievements ) {
		$config = $this->config;
		if ( $config->get( Constants::CONFIG_KEY_ENABLE_BETA_FEATURE )
			&& ExtensionRegistry::getInstance()->isLoaded( 'BetaFeatures' ) ) {
			$achievements[Constants::ACHV_KEY_ENABLE_ACHIEVEMENT_BADGES] = [
				'type' => 'instant',
				'priority' => 0,
			] + $this->getImages( Constants::ACHV_KEY_ENABLE_ACHIEVEMENT_BADGES );
		} elseif ( $config->get( Constants::CONFIG_KEY_REPLACE_ECHO_WELCOME ) ) {
			$achievements[Constants::ACHV_KEY_SIGN_UP] = [
				'type' => 'instant',
				'backfill' => SignUpFinder::SPEC,
				'priority' => 0,
			] + $this->getImages( Constants::ACHV_KEY_SIGN_UP );
		}
		if ( $config->get( Constants::CONFIG_KEY_REPLACE_ECHO_THANK_YOU_EDIT ) ) {
			$achievements[Constants::ACHV_KEY_EDIT_PAGE] = [
				'type' => 'stats',
				'backfill' => EditCountFinder::SPEC,
				'thresholds' => [ 1, 10, 100, 1000, 10000 ],
				'priority' => 200,
			] + $this->getImages( Constants::ACHV_KEY_EDIT_PAGE, 5 );
		}
		$achievements[Constants::ACHV_KEY_LONG_USER_PAGE] = [
			'type' => 'instant',
			'backfill' => LongUserPageFinder::SPEC,
			'priority' => 100,
		] + $this->getImages( Constants::ACHV_KEY_LONG_USER_PAGE );
		$achievements[Constants::ACHV_KEY_EDIT_SIZE] = [
			'type' => 'stats',
			'backfill' => EditSizeFinder::SPEC,
			'thresholds' => [ 1000, 5000, 10000, 50000, 100000 ],
			'priority' => 300,
		] + $this->getImages( Constants::ACHV_KEY_EDIT_SIZE, 5 );
		$achievements[Constants::ACHV_KEY_CREATE_PAGE] = [
			'type' => 'stats',
			'backfill' => CreatedPagesFinder::SPEC,
			'thresholds' => [ 1, 5, 30, 100, 300, 1000 ],
			'priority' => 300,
		] + $this->getImages( Constants::ACHV_KEY_CREATE_PAGE, 6 );
		foreach ( Constants::ACHV_KEYS_CONTRIBS as $day => $weekday ) {
			$achievements[$weekday] = [
				'type' => 'instant',
				'backfill' => WeekdayEditFinder::spec( $day ),
				'priority' => 500,
			] + $this->getImages( $weekday );
		}
		if ( $this->isVisualEditorTagUsed() ) {
			$achievements[Constants::ACHV_KEY_VISUAL_EDIT] = [
				'type' => 'instant',
				'priority' => 400,
			] + $this->getImages( Constants::ACHV_KEY_VISUAL_EDIT );
		}
		if ( self::isThanksEnabled() ) {
			$achievements[Constants::ACHV_KEY_THANKS] = [
				'type' => 'instant',
				'backfill' => FirstLogEntryFinder::spec( 'thanks' ),
				'priority' => 500,
			] + $this->getImages( Constants::ACHV_KEY_THANKS );
			$achievements[Constants::ACHV_KEY_BE_THANKED] = [
				'type' => 'instant',
				'backfill' => ThanksReceivedFinder::SPEC,
				'priority' => 500,
			] + $this->getImages( Constants::ACHV_KEY_BE_THANKED );
		}
		$achievements[Constants::ACHV_KEY_WATCH_PAGE] = [
			'type' => 'instant',
			'priority' => 500,
		] + $this->getImages( Constants::ACHV_KEY_WATCH_PAGE );
		if ( ExtensionRegistry::getInstance()->isLoaded( 'DarkMode' ) ) {
			$achievements[Constants::ACHV_KEY_DARK_MODE] = [
				'type' => 'instant',
				'priority' => 500,
			] + $this->getImages( Constants::ACHV_KEY_DARK_MODE );
		}
		$achievements[Constants::ACHV_KEY_COME_BACK] = [
			'type' => 'instant',
			'backfill' => ComeBackFinder::SPEC,
			'priority' => 500,
		] + $this->getImages( Constants::ACHV_KEY_COME_BACK );
		if ( $config->get( MainConfigNames::EnableUploads ) ) {
			$achievements[Constants::ACHV_KEY_UPLOAD_FILE] = [
				'type' => 'instant',
				'backfill' => FirstLogEntryFinder::spec( 'upload' ),
				'priority' => 500,
			] + $this->getImages( Constants::ACHV_KEY_UPLOAD_FILE );
		}
		$achievements[Constants::ACHV_KEY_ANNIVERSARY] = [
			'type' => 'stats',
			'backfill' => AnniversaryFinder::SPEC,
			'thresholds' => range( 1, 13 ),
			'priority' => 600,
		] + $this->getImages( Constants::ACHV_KEY_ANNIVERSARY, 13 );
		$achievements[Constants::ACHV_KEY_MOVE_PAGE] = [
			'type' => 'instant',
			'backfill' => FirstLogEntryFinder::spec( 'move' ),
			'priority' => 500,
		] + $this->getImages( Constants::ACHV_KEY_MOVE_PAGE );
		if ( ExtensionRegistry::getInstance()->isLoaded( 'Gadgets' ) ) {
			$achievements[Constants::ACHV_KEY_ENABLE_GADGET] = [
				'type' => 'instant',
				'priority' => 500,
			] + $this->getImages( Constants::ACHV_KEY_ENABLE_GADGET );
		}
		$achievements[Constants::ACHV_KEY_COLLABORATED_PAGE] = [
			'type' => 'stats',
			'backfill' => CollaboratedPageFinder::SPEC,
			'thresholds' => [ 1, 5, 20 ],
			'priority' => 300,
		] + $this->getImages( Constants::ACHV_KEY_COLLABORATED_PAGE, 3 );
	}

	/**
	 * Returns the images of a built-in achievement. Most social media do not show an SVG as
	 * a preview image, so the Open Graph image is the fallback one.
	 *
	 * @param string $key
	 * @param int $levels Number of thresholds of a stats achievement, which has an icon
	 *  for each threshold
	 * @return array
	 */
	private function getImages( string $key, int $levels = 0 ): array {
		$path = 'extensions/AchievementBadges/images/achievement-icon-';
		$images = [
			'icon' => $levels ? "$path$key-0.svg" : "$path$key.svg",
			'og-image' => $this->config->get( Constants::CONFIG_KEY_ACHIEVEMENT_FALLBACK_OG_IMAGE ),
		];
		for ( $i = 0; $i < $levels; $i++ ) {
			$images['icons'][] = "$path$key-$i.svg";
		}
		return $images;
	}

	private function isVisualEditorTagUsed(): bool {
		return ExtensionRegistry::getInstance()->isLoaded( 'VisualEditor' )
			&& $this->config->get( 'VisualEditorUseChangeTagging' );
	}

	private static function isThanksEnabled(): bool {
		return ExtensionRegistry::getInstance()->isLoaded( 'Thanks' );
	}

	/**
	 * @inheritDoc
	 */
	public function onSpecialAchievementsBeforeGetEarned( User $user ) {
		if ( $user->isAnon() ) {
			return;
		}
		$config = $this->config;
		$registry = $config->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		if ( !isset( $registry[Constants::ACHV_KEY_SIGN_UP] ) ) {
			return;
		}
		// An account older than the achievement gets it here, dated at its registration
		$this->achievementManager->award(
			Constants::ACHV_KEY_SIGN_UP,
			$user,
			$this->dateLookup->getFirstRegistration(
				$user->getActorId(),
				$user->getRegistration() ?: null
			)
		);
	}

	/**
	 * @inheritDoc
	 */
	public function onLocalUserCreated( $user, $autocreated ) {
		if ( $autocreated ) {
			return;
		}
		$config = $this->config;
		$registry = $config->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		if ( !isset( $registry[Constants::ACHV_KEY_SIGN_UP] ) ) {
			return;
		}
		$this->achievementManager->award( Constants::ACHV_KEY_SIGN_UP, $user );
	}

	/**
	 * @inheritDoc
	 */
	public function onUserSaveSettings( $user ) {
		if ( !$this->config->get( Constants::CONFIG_KEY_ENABLE_BETA_FEATURE ) ) {
			return;
		}
		if ( $this->userOptionsLookup->getOption( $user, Constants::PREF_KEY_ACHIEVEMENT_ENABLE ) ) {
			$this->achievementManager->award( Constants::ACHV_KEY_ENABLE_ACHIEVEMENT_BADGES, $user );
		}
	}

	/**
	 * Gives the upload achievement for a file uploaded from Special:Upload or the upload API,
	 * which UploadWizard uses.
	 *
	 * @inheritDoc
	 */
	public function onUploadComplete( $uploadBase ) {
		$registry = $this->config->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		if ( !isset( $registry[Constants::ACHV_KEY_UPLOAD_FILE] ) ) {
			return;
		}
		$uploader = $uploadBase->getLocalFile()->getUploader( File::RAW );
		if ( !$uploader || !$uploader->isRegistered() ) {
			return;
		}
		$user = $this->userFactory->newFromUserIdentity( $uploader );
		DeferredUpdates::addCallableUpdate( function () use ( $user ) {
			$this->achievementManager->award( Constants::ACHV_KEY_UPLOAD_FILE, $user );
		} );
	}

	/**
	 * Gives the page move achievement. Moving a page with its subpages or talk page runs
	 * this hook for each page, but the achievement is given only once.
	 *
	 * @inheritDoc
	 */
	public function onPageMoveComplete( $old, $new, $user, $pageid, $redirid, $reason, $revision ) {
		$registry = $this->config->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		if ( !isset( $registry[Constants::ACHV_KEY_MOVE_PAGE] ) || !$user->isRegistered() ) {
			return;
		}
		$user = $this->userFactory->newFromUserIdentity( $user );
		DeferredUpdates::addCallableUpdate( function () use ( $user ) {
			$this->achievementManager->award( Constants::ACHV_KEY_MOVE_PAGE, $user );
		} );
	}

	/**
	 * Gives the dark mode achievement when the user turns on the dark mode of the DarkMode
	 * extension, from its toggle link or from Special:Preferences, and the gadget achievement
	 * when the user turns on any gadget of the Gadgets extension.
	 *
	 * @inheritDoc
	 */
	public function onSaveUserOptions( UserIdentity $user, array &$modifiedOptions, array $originalOptions ) {
		$registry = $this->config->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		$keys = [];
		if ( isset( $registry[Constants::ACHV_KEY_DARK_MODE] ) &&
			self::isTurnedOn( Constants::PREF_KEY_DARK_MODE, $modifiedOptions, $originalOptions )
		) {
			$keys[] = Constants::ACHV_KEY_DARK_MODE;
		}
		if ( isset( $registry[Constants::ACHV_KEY_ENABLE_GADGET] ) ) {
			foreach ( $modifiedOptions as $option => $value ) {
				if ( str_starts_with( $option, Constants::PREF_KEY_GADGET_PREFIX ) &&
					self::isTurnedOn( $option, $modifiedOptions, $originalOptions )
				) {
					$keys[] = Constants::ACHV_KEY_ENABLE_GADGET;
					break;
				}
			}
		}
		if ( !$keys ) {
			return;
		}
		$user = $this->userFactory->newFromUserIdentity( $user );
		DeferredUpdates::addCallableUpdate( function () use ( $user, $keys ) {
			foreach ( $keys as $key ) {
				$this->achievementManager->award( $key, $user );
			}
		} );
	}

	private static function isTurnedOn( string $option, array $modifiedOptions, array $originalOptions ): bool {
		return !empty( $modifiedOptions[$option] ) && empty( $originalOptions[$option] );
	}

	/**
	 * Runs the daily checks on the first page view of each day in a session, so that a
	 * user who stays logged in for a long time is checked too. Later views of the day
	 * only read the session.
	 *
	 * @inheritDoc
	 */
	public function onBeforePageDisplay( $out, $skin ): void {
		$user = $out->getUser();
		if ( !$user->isNamed() ) {
			return;
		}
		$session = $out->getRequest()->getSession();
		$today = gmdate( 'Ymd', (int)ConvertibleTimestamp::time() );
		if ( $session->get( Constants::SESSION_KEY_DAILY_CHECK ) === $today ) {
			return;
		}
		$session->set( Constants::SESSION_KEY_DAILY_CHECK, $today );
		DeferredUpdates::addCallableUpdate( function () use ( $user ) {
			$this->checkDailyAchievements( $user );
		}, DeferredUpdates::POSTSEND );
	}

	/**
	 * Checks the achievements that depend on time rather than on an action.
	 * This is called at most once a day for each session.
	 *
	 * @param User $user
	 */
	private function checkDailyAchievements( User $user ): void {
		if ( !$this->achievementManager->canEarn( $user ) ) {
			return;
		}
		$this->checkAnniversaryAchievement( $user );
		$this->checkComeBackAchievement( $user );
		$this->checkCollaboratedPageAchievement( $user );
	}

	/**
	 * Checks how many other users edited a page the user created. It is checked daily rather
	 * than when the others edit, so that edits reverted in the meantime are left out.
	 *
	 * @param User $user
	 */
	private function checkCollaboratedPageAchievement( User $user ): void {
		$registry = $this->config->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		if ( !isset( $registry[Constants::ACHV_KEY_COLLABORATED_PAGE] ) ) {
			return;
		}
		$collaborations = $this->collaboratorLookup->getCollaborations( $user->getActorId() );
		$this->achievementManager->awardForStats(
			Constants::ACHV_KEY_COLLABORATED_PAGE,
			$user,
			CollaboratorLookup::getMaxCollaborators( $collaborations ),
			static fn ( int $threshold ) => CollaboratorLookup::getNthCollaboratorTimestamp(
				$collaborations,
				$threshold
			)
		);
	}

	private function checkAnniversaryAchievement( User $user ): void {
		$registration = $this->dateLookup->getFirstRegistration(
			$user->getActorId(),
			$user->getRegistration() ?: null
		);
		if ( !$registration ) {
			return;
		}
		$registered = ConvertibleTimestamp::convert( TS_UNIX, $registration );
		$registered = new DateTimeImmutable( "@$registered" );
		$now = new DateTimeImmutable( '@' . ConvertibleTimestamp::time() );
		$years = $registered->diff( $now )->y;
		if ( $years < 1 ) {
			return;
		}
		// Record each level at its anniversary, as several levels can be found at once
		$this->achievementManager->awardForStats(
			Constants::ACHV_KEY_ANNIVERSARY,
			$user,
			$years,
			static fn ( int $threshold ) => AchievementDateLookup::getAnniversaryTimestamp(
				$registration,
				$threshold
			)
		);
	}

	/**
	 * @inheritDoc
	 */
	public function onUserEditCountUpdate( $infos ): void {
		foreach ( $infos as $info ) {
			$user = $this->userFactory->newFromUserIdentity( $info->getUser() );
			$actorId = $user->getActorId();
			$this->achievementManager->awardForStats(
				Constants::ACHV_KEY_EDIT_PAGE,
				$user,
				$user->getEditCount(),
				fn ( int $threshold ) => $this->dateLookup->getNthEditTimestamp( $actorId, $threshold )
			);
		}
	}

	/**
	 * @inheritDoc
	 */
	public function onPageSaveComplete(
		$wikiPage,
		$user,
		$summary,
		$flags,
		$revisionRecord,
		$editResult
	) {
		if ( $editResult->isNullEdit() ) {
			LoggerFactory::getInstance( 'AchievementBadges' )->debug( 'null edit is ignored.' );
			return;
		} elseif ( $editResult->isRevert() ) {
			LoggerFactory::getInstance( 'AchievementBadges' )->debug( 'revert is ignored.' );
			return;
		}
		$user = $this->userFactory->newFromUserIdentity( $user );
		if ( $user->isAnon() ) {
			return;
		}

		DeferredUpdates::addCallableUpdate(
			function () use ( $wikiPage, $user, $revisionRecord, $editResult ) {
				$this->checkEditAchievements( $wikiPage, $user, $revisionRecord, $editResult );
			},
			DeferredUpdates::POSTSEND
		);
	}

	private function checkEditAchievements(
		WikiPage $wikiPage,
		User $user,
		RevisionRecord $revisionRecord,
		EditResult $editResult
	): void {
		if ( $wikiPage->getTitle()->equals( $user->getUserPage() ) &&
			$revisionRecord->getSize() > Constants::LONG_USER_PAGE_BYTES ) {
				$this->achievementManager->award( Constants::ACHV_KEY_LONG_USER_PAGE, $user );
		}
		// Set user's timezone!
		$userTimestamp = MWTimestamp::getInstance( $revisionRecord->getTimestamp() );
		$userTimestamp->offsetForUser( $user );
		// Weekday badges start from the second day the user edits, so that the first
		// edit does not earn a weekday badge along with the other first-edit badges.
		$firstEdit = $this->userEditTracker->getFirstEditTimestamp( $user );
		if ( $firstEdit !== false ) {
			$firstEditTimestamp = MWTimestamp::getInstance( $firstEdit );
			$firstEditTimestamp->offsetForUser( $user );
			if ( $firstEditTimestamp->format( 'Ymd' ) !== $userTimestamp->format( 'Ymd' ) ) {
				$weekday = (int)$userTimestamp->format( 'w' );
				$this->achievementManager->award( Constants::ACHV_KEYS_CONTRIBS[$weekday], $user );
			}
		}

		$dbr = $this->dbProvider->getReplicaDatabase();

		if ( $editResult->isNew() ) {
			$newPages = $this->revisionStore->newSelectQueryBuilder( $dbr )
				->clearFields()
				->where( [
					'actor_user' => $user->getId(),
					'rev_parent_id' => 0,
					$dbr->bitAnd(
						'rev_deleted', RevisionRecord::DELETED_USER
						) . ' != ' . RevisionRecord::DELETED_USER,
				] )
				->limit( 1000 )
				->caller( __METHOD__ )
				->fetchRowCount();
			$actorId = $user->getActorId();
			$this->achievementManager->awardForStats(
				Constants::ACHV_KEY_CREATE_PAGE,
				$user,
				$newPages,
				fn ( int $threshold ) => $this->dateLookup->getNthCreatedPageTimestamp( $actorId, $threshold )
			);
			$this->achievementManager->awardForStats(
				Constants::ACHV_KEY_EDIT_SIZE,
				$user,
				$revisionRecord->getSize()
			);
		} else {
			$parentRevision = $revisionRecord->getParentId();
			$parentRevision = $this->revisionStore->getRevisionById( $parentRevision );
			$diff = $revisionRecord->getSize() - $parentRevision->getSize();
			if ( $diff > 0 ) {
				$this->achievementManager->awardForStats(
					Constants::ACHV_KEY_EDIT_SIZE,
					$user,
					$diff
				);
			}
		}
	}

	/**
	 * Gives the come-back achievement when a user who has not edited for a long time visits
	 * the wiki again. The visit counts even before the user edits again, so a user who comes
	 * back only to read also gets it.
	 *
	 * @param User $user
	 */
	private function checkComeBackAchievement( User $user ): void {
		$registry = $this->config->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		if ( !isset( $registry[Constants::ACHV_KEY_COME_BACK] ) ) {
			return;
		}
		$lastEdit = $this->userEditTracker->getLatestEditTimestamp( $user );
		if ( $lastEdit === false ) {
			return;
		}
		$awaySince = ConvertibleTimestamp::time() - Constants::COME_BACK_AWAY_SECONDS;
		if ( (int)ConvertibleTimestamp::convert( TS_UNIX, $lastEdit ) > $awaySince ) {
			return;
		}
		$this->achievementManager->award( Constants::ACHV_KEY_COME_BACK, $user );
	}

	/** @inheritDoc */
	public function onChangeTagsAfterUpdateTags( $addedTags, $removedTags,
		$prevTags, $rc_id, $rev_id, $log_id, $params, $rc, $user ) {
		if ( $this->isVisualEditorTagUsed() && in_array( 'visualeditor', $addedTags ) ) {
			// The given $user is empty when visual editing
			$user = $this->revisionStore->getRevisionById( $rev_id )->getUser();
			$user = $this->userFactory->newFromUserIdentity( $user );
			$this->achievementManager->award( Constants::ACHV_KEY_VISUAL_EDIT, $user );
		}
	}

	/** @inheritDoc */
	public function onAPIAfterExecute( $module ) {
		$moduleName = $module->getModuleName();
		if ( $moduleName === 'watch' ) {
			$this->checkWatchAchievement( $module );
			return;
		}
		if ( $moduleName !== 'thank' ) {
			return;
		}
		$user = $module->getUser();
		$result = $module->getResult()->getResultData();
		if ( !isset( $result['result'] ) ) {
			return;
		}
		$result = $result['result'];
		if ( !isset( $result['recipient'] ) || !$result['success'] ) {
			return;
		}
		$recipient = $this->userFactory->newFromName( $result['recipient'] );
		if ( !$recipient ) {
			return;
		}
		LoggerFactory::getInstance( 'AchievementBadges' )->debug( "$user thanks to $recipient" );
		$this->achievementManager->award( Constants::ACHV_KEY_THANKS, $user );
		$this->achievementManager->award( Constants::ACHV_KEY_BE_THANKED, $recipient );
	}

	/**
	 * Watching a page from the watch star calls the watch API module. Pages watched
	 * because of an edit do not count, as an edit does not call this module.
	 *
	 * @param ApiBase $module
	 */
	private function checkWatchAchievement( ApiBase $module ): void {
		$user = $module->getUser();
		if ( !$user->isNamed() ) {
			return;
		}
		$results = $module->getResult()->getResultData( [ 'watch' ], [ 'Strip' => 'all' ] );
		if ( !is_array( $results ) ) {
			return;
		}
		foreach ( $results as $result ) {
			if ( is_array( $result ) && !empty( $result['watched'] ) ) {
				$this->achievementManager->award( Constants::ACHV_KEY_WATCH_PAGE, $user );
				return;
			}
		}
	}
}
