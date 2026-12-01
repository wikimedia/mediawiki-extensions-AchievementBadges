<?php

namespace MediaWiki\Extension\AchievementBadges;

use MediaWiki\Config\Config;
use MediaWiki\MainConfigNames;
use WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Counts how many users have earned each achievement, to show the share of users who have earned
 * it, like the global achievement stats of game platforms.
 *
 * The share is of the users who have earned any achievement. With $wgMiserMode, the counts are
 * stored in the query cache by updateSpecialPages.php, like expensive query pages. Otherwise they
 * are kept in the main WAN cache for a day.
 */
class AchievementStatistics {

	/** The type of the rows in the querycache and querycache_info tables */
	public const QUERY_CACHE_TYPE = 'AchievementBadgesStatistics';

	/** The title of the querycache row that holds the number of users who earned any achievement */
	private const TOTAL_ROW_TITLE = '';

	private Config $config;
	private IConnectionProvider $dbProvider;
	private WANObjectCache $wanCache;

	public function __construct(
		Config $config,
		IConnectionProvider $dbProvider,
		WANObjectCache $wanCache
	) {
		$this->config = $config;
		$this->dbProvider = $dbProvider;
		$this->wanCache = $wanCache;
	}

	/**
	 * Store the counts in the query cache. Run by updateSpecialPages.php through
	 * $wgSpecialPageCacheUpdates.
	 *
	 * @param IDatabase $dbw
	 */
	public function updateQueryCache( IDatabase $dbw ): void {
		$stats = $this->compute( $this->dbProvider->getReplicaDatabase( false, 'vslow' ) );
		$rows = [ [
			'qc_type' => self::QUERY_CACHE_TYPE,
			'qc_namespace' => NS_MAIN,
			'qc_title' => self::TOTAL_ROW_TITLE,
			'qc_value' => $stats['total'],
		] ];
		foreach ( $stats['earners'] as $key => $count ) {
			$rows[] = [
				'qc_type' => self::QUERY_CACHE_TYPE,
				'qc_namespace' => NS_MAIN,
				'qc_title' => (string)$key,
				'qc_value' => $count,
			];
		}

		$dbw->doAtomicSection( __METHOD__, static function ( IDatabase $dbw, $fname ) use ( $rows ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'querycache' )
				->where( [ 'qc_type' => self::QUERY_CACHE_TYPE ] )
				->caller( $fname )->execute();
			$dbw->newInsertQueryBuilder()
				->insertInto( 'querycache' )
				->rows( $rows )
				->caller( $fname )->execute();
			$dbw->newInsertQueryBuilder()
				->insertInto( 'querycache_info' )
				->row( [ 'qci_type' => self::QUERY_CACHE_TYPE, 'qci_timestamp' => $dbw->timestamp() ] )
				->onDuplicateKeyUpdate()
				->uniqueIndexFields( [ 'qci_type' ] )
				->set( [ 'qci_timestamp' => $dbw->timestamp() ] )
				->caller( $fname )->execute();
		} );
	}

	/**
	 * @return array<string,float> The percentage of users who have earned each achievement among
	 *   the users who have earned any achievement, keyed by the key suffixed with the index for a
	 *   level of a stats achievement. Empty if nothing is counted yet.
	 */
	public function getEarnedPercentages(): array {
		$stats = $this->config->get( MainConfigNames::MiserMode )
			? $this->fetchFromQueryCache()
			: $this->wanCache->getWithSetCallback(
				$this->wanCache->makeKey( 'achievementbadges-statistics' ),
				WANObjectCache::TTL_DAY,
				fn () => $this->compute( $this->dbProvider->getReplicaDatabase() )
			);
		if ( $stats['total'] === 0 ) {
			return [];
		}
		$percentages = [];
		foreach ( $stats['earners'] as $key => $count ) {
			$percentages[$key] = $count / $stats['total'] * 100;
		}
		return $percentages;
	}

	/**
	 * @return array{total:int,earners:array<string,int>}
	 */
	private function fetchFromQueryCache(): array {
		$res = $this->dbProvider->getReplicaDatabase()->newSelectQueryBuilder()
			->select( [ 'qc_title', 'qc_value' ] )
			->from( 'querycache' )
			->where( [ 'qc_type' => self::QUERY_CACHE_TYPE ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$stats = [ 'total' => 0, 'earners' => [] ];
		foreach ( $res as $row ) {
			if ( $row->qc_title === self::TOTAL_ROW_TITLE ) {
				$stats['total'] = (int)$row->qc_value;
			} else {
				$stats['earners'][$row->qc_title] = (int)$row->qc_value;
			}
		}
		return $stats;
	}

	/**
	 * @param IReadableDatabase $dbr
	 * @return array{total:int,earners:array<string,int>} The number of users who have earned any
	 *   achievement, and the number of users who have earned each achievement
	 */
	private function compute( IReadableDatabase $dbr ): array {
		$registry = $this->config->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		$disabled = $this->config->get( Constants::CONFIG_KEY_DISABLED_ACHIEVEMENTS );

		$query = Achievement::getQueryInfo( $dbr );
		$total = (int)$dbr->newSelectQueryBuilder()
			->select( 'COUNT(DISTINCT log_actor)' )
			->tables( $query['tables'] )
			->where( $query['conds'] )
			->caller( __METHOD__ )
			->fetchField();

		// The levels of a stats achievement are awarded in order, one log entry for each level, so
		// a user who has n entries of the achievement has reached the (n-1)-index level.
		$perUser = $dbr->newSelectQueryBuilder()
			->select( [ 'log_action', 'entries' => 'COUNT(*)' ] )
			->tables( $query['tables'] )
			->where( $query['conds'] )
			->groupBy( [ 'log_action', 'log_actor' ] )
			->caller( __METHOD__ );
		$res = $dbr->newSelectQueryBuilder()
			->select( [ 'log_action', 'entries', 'users' => 'COUNT(*)' ] )
			->from( $perUser, 'per_user' )
			->groupBy( [ 'log_action', 'entries' ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$usersByEntries = [];
		foreach ( $res as $row ) {
			$usersByEntries[$row->log_action][(int)$row->entries] = (int)$row->users;
		}

		$earners = [];
		foreach ( $registry as $key => $info ) {
			if ( in_array( $key, $disabled ) ) {
				continue;
			}
			$counts = $usersByEntries[$key] ?? [];
			if ( ( $info['type'] ?? 'instant' ) === 'stats' ) {
				$max = count( $info['thresholds'] );
				for ( $i = 0; $i < $max; $i++ ) {
					$earners["$key-$i"] = array_sum( array_filter(
						$counts,
						static fn ( $entries ) => $entries > $i,
						ARRAY_FILTER_USE_KEY
					) );
				}
			} else {
				$earners[$key] = array_sum( $counts );
			}
		}

		return [ 'total' => $total, 'earners' => $earners ];
	}
}
