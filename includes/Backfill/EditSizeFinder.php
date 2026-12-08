<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use Wikimedia\Rdbms\IConnectionProvider;

/**
 * edit-size: the first edit that added as many bytes as each level
 */
class EditSizeFinder implements AchievementFinder {
	public const SPEC = [
		'class' => self::class,
		'services' => [ 'ConnectionProvider' ],
	];

	private IConnectionProvider $dbProvider;

	public function __construct( IConnectionProvider $dbProvider ) {
		$this->dbProvider = $dbProvider;
	}

	/** @inheritDoc */
	public function find( array $achievement ): array {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$reached = [];
		foreach ( $achievement['thresholds'] as $threshold ) {
			$rows = $dbr->newSelectQueryBuilder()
				->select( [ 'actor_user', 'actor_name', 'first' => 'MIN(r.rev_timestamp)' ] )
				->from( 'revision', 'r' )
				->leftJoin( 'revision', 'p', 'p.rev_id = r.rev_parent_id' )
				->join( 'actor', null, 'actor_id = r.rev_actor' )
				->where( [ 'actor_user IS NOT NULL' ] )
				->andWhere(
					'(r.rev_parent_id = 0 AND r.rev_len >= ' . (int)$threshold . ') OR ' .
					// Added bytes. The lengths are unsigned, so do not subtract them.
					'(p.rev_len IS NOT NULL AND r.rev_len >= p.rev_len + ' . (int)$threshold . ')'
				)
				->andWhere( BackfillQueries::getNotRevertConds( $dbr, 'r.rev_id' ) )
				->groupBy( [ 'actor_user', 'actor_name' ] )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $rows as $row ) {
				$reached[(int)$row->actor_user]['name'] = $row->actor_name;
				$reached[(int)$row->actor_user]['levels'][$threshold] = $row->first;
			}
		}
		$users = [];
		foreach ( $reached as $userId => [ 'name' => $name, 'levels' => $levels ] ) {
			$users[] = [
				$userId,
				$name,
				max( array_keys( $levels ) ),
				static fn ( int $threshold ) => $levels[$threshold] ?? null,
			];
		}
		return $users;
	}
}
