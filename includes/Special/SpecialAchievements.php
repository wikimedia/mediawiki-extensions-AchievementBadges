<?php

namespace MediaWiki\Extension\AchievementBadges\Special;

use LogEntryBase;
use MediaWiki\Extension\AchievementBadges\Achievement;
use MediaWiki\Extension\AchievementBadges\AchievementStatistics;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Extension\AchievementBadges\Hooks\HookRunner;
use MediaWiki\Extension\BetaFeatures\BetaFeatures;
use MediaWiki\Html\TemplateParser;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\User\UserFactory;
use Psr\Log\LoggerInterface;
use SpecialPage;
use User;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Special page
 *
 * @file
 */

class SpecialAchievements extends SpecialPage {

	public const PAGE_NAME = 'Achievements';

	private AchievementStatistics $statistics;
	private HookRunner $hookRunner;
	private IConnectionProvider $dbProvider;
	private UserFactory $userFactory;
	private TemplateParser $templateParser;
	private LoggerInterface $logger;
	private ?User $target = null;

	/** @var array<string,float>|null */
	private ?array $earnedPercentages = null;

	public function __construct(
		AchievementStatistics $statistics,
		HookRunner $hookRunner,
		IConnectionProvider $dbProvider,
		UserFactory $userFactory
	) {
		parent::__construct( self::PAGE_NAME );
		$this->statistics = $statistics;
		$this->hookRunner = $hookRunner;
		$this->dbProvider = $dbProvider;
		$this->userFactory = $userFactory;
		$this->templateParser = new TemplateParser( __DIR__ . '/../templates' );
		$this->logger = LoggerFactory::getInstance( 'AchievementBadges' );
	}

	/** @inheritDoc */
	public function execute( $subPage ) {
		// $this->target should be set before output of the header
		$viewer = $this->getUser();
		$target = $this->target = $this->getObtainerFromSubPage( $subPage ) ?? $viewer;
		parent::execute( $subPage );
		$config = $this->getConfig();
		$out = $this->getOutput();
		$betaConfigEnabled = $config->get( Constants::CONFIG_KEY_ENABLE_BETA_FEATURE );
		$targetEnabledBeta = $betaConfigEnabled && BetaFeatures::isFeatureEnabled( $target,
			Constants::PREF_KEY_ACHIEVEMENT_ENABLE );
		if ( $betaConfigEnabled ) {
			$out->addWikiMsg( 'achievementbadges-beta-notice' );
		}
		if ( $target->equals( $viewer ) && $betaConfigEnabled ) {
			// An anonymous user can't enable beta features
			$this->requireLogin( 'achievementbadges-anon-text' );
		}
		if ( $betaConfigEnabled && !$targetEnabledBeta ) {
			if ( $target->equals( $viewer ) ) {
				$msg = $this->msg( 'achievementbadges-disabled', $viewer->getName() );
			} else {
				$msg = $this->msg( 'achievementbadges-target-not-disabled-ab', $target->getName() );
			}
			$out->addWikiTextAsInterface( $msg->parse() );
			return;
		}

		$this->addHelpLink( 'Extension:AchievementBadges' );
		$out->addModuleStyles( 'ext.achievementbadges.special.achievements.styles' );
		$allAchvs = $config->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		uasort( $allAchvs, static function ( $a, $b ) {
			$a = $a['priority'] ?? Constants::DEFAULT_ACHIEVEMENT_PRIORITY;
			$b = $b['priority'] ?? Constants::DEFAULT_ACHIEVEMENT_PRIORITY;
			return $a - $b;
		} );

		$this->earnedPercentages = $this->statistics->getEarnedPercentages();
		$this->hookRunner->onSpecialAchievementsBeforeGetEarned( $target );
		$earnedAchvs = $target->isAnon() ? [] : $this->getEarnedAchievementData( $target );
		$this->logger->debug( "User $target achieved " . count( $earnedAchvs ) . ' (' .
			implode( ', ', array_keys( $earnedAchvs ) ) . ") achievements of " . count( $allAchvs ) );

		$dataEarnedAchvs = [];
		$dataNotEarningAchvs = [];
		$lang = $this->getLanguage();
		$showNotEarned = $target->equals( $this->getUser() );

		foreach ( $allAchvs as $key => $info ) {
			$icon = Achievement::getAchievementIcon( $lang, $info['icon'] ?? null );
			if ( $info['type'] === 'stats' ) {
				$max = count( $info['thresholds'] );
				for ( $i = 0; $i < $max; $i++ ) {
					$suffixedKey = "$key-$i";
					$icon = Achievement::getAchievementIcon( $lang, Achievement::getIconPath( $info, $i ) );
					$isEarned = array_key_exists( $suffixedKey, $earnedAchvs );
					$timestamp = $earnedAchvs[$suffixedKey] ?? null;
					$new = $this->getDataAchievement( $suffixedKey, $icon, $target, $isEarned, $timestamp );
					if ( $isEarned ) {
						$dataEarnedAchvs[] = $new;
					} elseif ( $showNotEarned ) {
						$dataNotEarningAchvs[] = $new;
					}
				}
			} else {
				$isEarned = array_key_exists( $key, $earnedAchvs );
				$timestamp = $earnedAchvs[$key] ?? null;
				$new = $this->getDataAchievement( $key, $icon, $target, $isEarned, $timestamp );

				if ( $isEarned ) {
					$dataEarnedAchvs[] = $new;
				} elseif ( $showNotEarned ) {
					$dataNotEarningAchvs[] = $new;
				}
			}
		}

		$out->addHTML( $this->templateParser->processTemplate( 'SpecialAchievements', [
			'has-earned-achievements' => (bool)$dataEarnedAchvs,
			'data-earned-achievements' => $dataEarnedAchvs,
			'has-not-earning-achievements' => (bool)$dataNotEarningAchvs,
			'data-not-earning-achievements' => $dataNotEarningAchvs,
			'msg-header-not-earning-achievements' => $this->msg(
				'special-achievements-header-not-earning-achievements', $target->getName() ),
		] ) );
	}

	private function getObtainerFromSubPage( ?string $subPage ): ?User {
		if ( !$subPage ) {
			return null;
		}
		$user = $this->userFactory->newFromName( $subPage );
		if ( !$user ) {
			return null;
		}
		return $user;
	}

	private function getDataAchievement(
		string $key,
		string $icon,
		User $user,
		bool $isEarned,
		?string $timestamp = null
	): array {
		$data = [
			'text-type' => $key,
			'text-class' => implode( ' ', [
				'achievement',
				$isEarned ? 'earned' : 'not-earning',
			] ),
			// Keep the badge a surprise until it is earned
			'text-icon' => $isEarned ? $icon : Achievement::getAchievementIcon( $this->getLanguage(),
				'extensions/AchievementBadges/images/achievement-icon-hidden.svg' ),
			'text-name' => $this->msg( "achievementbadges-achievement-name-$key", $user->getName() )->text(),
		];
		if ( $isEarned ) {
			$data['html-description'] = $this->msg( "achievementbadges-achievement-description-$key", $user->getName() )
				->parse();
			[ $timePeriod, $timestamp ] = Achievement::getHumanTimes( $this->getLanguage(), $user, $timestamp );
			$data['data-time'] = [
				'text-timestamp' => $timestamp,
				'text-time-period' => $timePeriod,
			];
		} else {
			$data['html-hint'] = $this->msg( "achievementbadges-achievement-hint-$key", $user->getName() )->parse();
		}

		if ( isset( $this->earnedPercentages[$key] ) ) {
			$data['text-earned-percentage'] = $this->msg( 'achievementbadges-earned-percentage' )
				->numParams( round( $this->earnedPercentages[$key], 1 ) )
				->text();
		}

		return $data;
	}

	/**
	 * @param User $user
	 * @return string[]
	 */
	private function getEarnedAchievementData( User $user ): array {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$query = Achievement::getQueryInfo( $dbr );
		$query['conds'] = array_merge( $query['conds'], [
			'log_actor' => $user->getActorId(),
		] );
		unset( $query['fields'] );
		$rows = $dbr->newSelectQueryBuilder()
			->select( [
				'log_action',
				'log_params',
				'log_timestamp',
			] )
			->queryInfo( $query )
			->caller( __METHOD__ )
			->fetchResultSet();

		$achvs = [];
		foreach ( $rows as $row ) {
			$params = LogEntryBase::extractParams( $row->log_params );
			// $this->logger->debug( 'A log is founded with param: ' .
			// str_replace( "\n", ' ', print_r( $params, true ) ) );
			if ( isset( $params['5::index'] ) ) {
				$key = $row->log_action;
				$index = $params['5::index'];
				$achvs["$key-$index"] = $row->log_timestamp;
			} else {
				$achvs[$row->log_action] = $row->log_timestamp;
			}
		}
		return $achvs;
	}

	/** @inheritDoc */
	public function getDescription() {
		if ( $this->target && !$this->getUser()->equals( $this->target ) ) {
			return $this->msg( 'special-achievements-other-user', $this->target->getName() );
		}
		return $this->msg( 'special-achievements' );
	}

	/** @inheritDoc */
	protected function getGroupName() {
		return 'users';
	}
}
