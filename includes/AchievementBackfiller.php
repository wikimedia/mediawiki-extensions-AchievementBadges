<?php

namespace MediaWiki\Extension\AchievementBadges;

use MediaWiki\Config\Config;
use MediaWiki\Extension\AchievementBadges\Backfill\AchievementFinder;
use MediaWiki\Extension\AchievementBadges\Backfill\BackfillQueries;
use MediaWiki\Logging\LogPage;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\User\UserNameUtils;
use Wikimedia\ObjectFactory\ObjectFactory;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Gives achievements that users earned before the achievements existed, or that would
 * otherwise be given only on their next visit or edit, at the time they earned them.
 * An achievement can be backfilled when its definition has a 'backfill' entry, an
 * ObjectFactory spec of an AchievementFinder that finds who earned it from past records.
 *
 * Levels that the user already has are left as they are, and only the missing levels are
 * added.
 */
class AchievementBackfiller {
	private Config $config;
	private IConnectionProvider $dbProvider;
	private AchievementManager $manager;
	private UserNameUtils $userNameUtils;
	private ObjectFactory $objectFactory;

	public function __construct(
		Config $config,
		IConnectionProvider $dbProvider,
		AchievementManager $manager,
		UserNameUtils $userNameUtils,
		ObjectFactory $objectFactory
	) {
		$this->config = $config;
		$this->dbProvider = $dbProvider;
		$this->manager = $manager;
		$this->userNameUtils = $userNameUtils;
		$this->objectFactory = $objectFactory;
	}

	/**
	 * @return array[] Definitions of the registered achievements that can be backfilled,
	 *  keyed by achievement key
	 */
	private function getBackfillable(): array {
		return array_filter(
			$this->config->get( Constants::CONFIG_KEY_ACHIEVEMENTS ),
			static fn ( array $achievement ) => isset( $achievement['backfill'] )
		);
	}

	/**
	 * @return string[] Keys of the registered achievements that can be backfilled
	 */
	public function getBackfillableKeys(): array {
		return array_keys( $this->getBackfillable() );
	}

	/**
	 * @param string[]|null $keys Achievements to give, or null for all of them
	 * @param bool $dryRun Only find the achievements, without giving them
	 * @param bool $notify Notify the users of the achievements they are given
	 * @param callable|null $output Called with a line for each achievement found or skipped
	 * @return int[][] Number of users given each level, keyed by achievement key and then by
	 *  level index. Instant achievements have only the level 0.
	 */
	public function backfill(
		?array $keys,
		bool $dryRun,
		bool $notify = false,
		?callable $output = null
	): array {
		$output ??= static function ( string $line ): void {
		};
		$achievements = $this->getBackfillable();
		if ( $keys !== null ) {
			$achievements = array_intersect_key( $achievements, array_fill_keys( $keys, true ) );
		}

		$awards = [];
		foreach ( $achievements as $key => $achievement ) {
			/** @var AchievementFinder $finder */
			$finder = $this->objectFactory->createObject(
				$achievement['backfill'],
				[ 'assertClass' => AchievementFinder::class ]
			);
			$users = $finder->find( $achievement );
			$awards[$key] = ( $achievement['type'] ?? 'instant' ) === 'stats' ?
				$this->planStats( $key, $achievement['thresholds'], $users, $output ) :
				$this->planInstant( $key, $users, $output );
		}

		$counts = [];
		foreach ( $awards as $key => $keyAwards ) {
			$counts[$key] = [];
			foreach ( $keyAwards as [ , $levels ] ) {
				foreach ( $levels as $level => $timestamp ) {
					$counts[$key][$level] = ( $counts[$key][$level] ?? 0 ) + 1;
				}
			}
		}
		if ( !$dryRun ) {
			$this->give( $achievements, $awards, $notify );
		}
		return $counts;
	}

	/**
	 * @param array[] $achievements
	 * @param array[] $awards Return values of planInstant() and planStats(), keyed by
	 *  achievement key
	 * @param bool $notify
	 */
	private function give( array $achievements, array $awards, bool $notify ): void {
		$ticket = $this->dbProvider->getEmptyTransactionTicket( __METHOD__ );
		$given = 0;
		foreach ( $awards as $key => $keyAwards ) {
			$thresholds = $achievements[$key]['thresholds'] ?? null;
			foreach ( $keyAwards as [ $user, $levels, $getTimestamp ] ) {
				if ( $thresholds === null ) {
					$this->manager->award( $key, $user, $levels[0], $notify );
				} else {
					$byThreshold = [];
					foreach ( $levels as $level => $timestamp ) {
						$byThreshold[$thresholds[$level]] = $timestamp;
					}
					$this->manager->awardForStats(
						$key,
						$user,
						array_key_last( $byThreshold ),
						static fn ( int $threshold ) => $byThreshold[$threshold] ?? $getTimestamp( $threshold ),
						$notify
					);
				}
				$given++;
				if ( $given % BackfillQueries::BATCH_SIZE === 0 ) {
					$this->dbProvider->commitAndWaitForReplication( __METHOD__, $ticket );
				}
			}
		}
		$this->dbProvider->commitAndWaitForReplication( __METHOD__, $ticket );
	}

	/**
	 * @param string $key
	 * @param array[] $users Return value of AchievementFinder::find()
	 * @param callable $output
	 * @return array[] [ user, [ 0 => timestamp ], null ] for each user who does not have the
	 *  achievement yet
	 */
	private function planInstant( string $key, array $users, callable $output ): array {
		$earned = $this->getEarnedCounts( $key );
		$awards = [];
		foreach ( $users as [ $userId, $userName, $timestamp ] ) {
			if ( isset( $earned[$userName] ) ) {
				continue;
			}
			$user = $this->getUserThatCanEarn( $key, $userId, $userName, $output );
			if ( !$user ) {
				continue;
			}
			$output( "$userName $key: $timestamp\n" );
			$awards[] = [ $user, [ 0 => $timestamp ], null ];
		}
		return $awards;
	}

	/**
	 * @param string $key
	 * @param int[] $thresholds
	 * @param array[] $users Return value of AchievementFinder::find()
	 * @param callable $output
	 * @return array[] [ user, timestamps of the missing levels keyed by level index,
	 *  timestamp getter ] for each user who has missing levels
	 */
	private function planStats( string $key, array $thresholds, array $users, callable $output ): array {
		$earned = $this->getEarnedCounts( $key );
		$numThresholds = count( $thresholds );
		$awards = [];
		foreach ( $users as [ $userId, $userName, $value, $getTimestamp ] ) {
			$first = $earned[$userName] ?? 0;
			if ( $first >= $numThresholds || $value < $thresholds[$first] ) {
				continue;
			}
			$user = $this->getUserThatCanEarn( $key, $userId, $userName, $output );
			if ( !$user ) {
				continue;
			}
			$levels = [];
			for ( $i = $first; $i < $numThresholds && $value >= $thresholds[$i]; $i++ ) {
				$timestamp = $getTimestamp( $thresholds[$i] );
				if ( $timestamp === null ) {
					$output( "$userName $key-$i: skipped, the date is not known\n" );
					break;
				}
				$timestamp = ConvertibleTimestamp::convert( TS_MW, $timestamp );
				$output( "$userName $key-$i: $timestamp\n" );
				$levels[$i] = $timestamp;
			}
			if ( $levels ) {
				$awards[] = [ $user, $levels, $getTimestamp ];
			}
		}
		return $awards;
	}

	private function getUserThatCanEarn(
		string $key,
		int $userId,
		string $userName,
		callable $output
	): ?UserIdentityValue {
		// Old accounts can have names that are no longer valid, such as ones with a
		// namespace prefix. Logging for them fails, so leave them out.
		if ( !$this->userNameUtils->isValid( $userName ) ) {
			$output( "$userName $key: skipped, invalid user name\n" );
			return null;
		}
		$user = new UserIdentityValue( $userId, $userName );
		return $this->manager->canEarn( $user ) ? $user : null;
	}

	/**
	 * @param string $key
	 * @return int[] Number of levels each user has, keyed by user name. 1 for an instant
	 *  achievement.
	 */
	private function getEarnedCounts( string $key ): array {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'actor_name', 'earned' => 'COUNT(*)' ] )
			->from( 'logging' )
			->join( 'actor', null, 'actor_id = log_actor' )
			->where( [
				'log_type' => Constants::LOG_TYPE,
				'log_action' => $key,
				$dbr->bitAnd( 'log_deleted', LogPage::DELETED_ACTION | LogPage::DELETED_USER ) . ' = 0',
			] )
			->groupBy( 'actor_name' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$earned = [];
		foreach ( $rows as $row ) {
			$earned[$row->actor_name] = (int)$row->earned;
		}
		return $earned;
	}
}
