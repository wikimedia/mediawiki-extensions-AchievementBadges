<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use MediaWiki\Extension\AchievementBadges\AchievementDateLookup;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * edit-page: the n-th edit for each level. The edit count also counts edits on pages that
 * were deleted later.
 */
class EditCountFinder implements AchievementFinder {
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
		$dateLookup = new AchievementDateLookup( $this->dbProvider );
		$users = [];
		foreach ( BackfillQueries::getUsers( $this->dbProvider->getReplicaDatabase() ) as $row ) {
			$actorId = (int)$row->actor_id;
			if ( $actorId === 0 || (int)$row->user_editcount === 0 ) {
				continue;
			}
			$users[] = [
				(int)$row->user_id,
				$row->user_name,
				(int)$row->user_editcount,
				fn ( int $threshold ) => $dateLookup->getNthEditTimestamp( $actorId, $threshold ) ??
					$this->getNthEditIncludingDeleted( $actorId, $threshold ),
			];
		}
		return $users;
	}

	/**
	 * @param int $actorId
	 * @param int $n
	 * @return string|null Timestamp of the n-th edit among the edits that stay and the
	 *  deleted ones
	 */
	private function getNthEditIncludingDeleted( int $actorId, int $n ): ?string {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$timestamps = array_merge(
			$dbr->newSelectQueryBuilder()
				->select( 'rev_timestamp' )
				->from( 'revision' )
				->where( [ 'rev_actor' => $actorId ] )
				->caller( __METHOD__ )
				->fetchFieldValues(),
			$dbr->newSelectQueryBuilder()
				->select( 'ar_timestamp' )
				->from( 'archive' )
				->where( [ 'ar_actor' => $actorId ] )
				->caller( __METHOD__ )
				->fetchFieldValues()
		);
		if ( count( $timestamps ) < $n ) {
			return null;
		}
		sort( $timestamps );
		return $timestamps[$n - 1];
	}
}
