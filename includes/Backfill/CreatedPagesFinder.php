<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use MediaWiki\Extension\AchievementBadges\AchievementDateLookup;
use MediaWiki\Revision\RevisionRecord;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * create-page: the n-th page the user created for each level
 */
class CreatedPagesFinder implements AchievementFinder {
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
			if ( $actorId === 0 ) {
				continue;
			}
			$created = $this->countCreatedPages( $actorId );
			if ( $created > 0 ) {
				$users[] = [
					(int)$row->user_id,
					$row->user_name,
					$created,
					static fn ( int $threshold ) => $dateLookup->getNthCreatedPageTimestamp( $actorId, $threshold ),
				];
			}
		}
		return $users;
	}

	/**
	 * Counts as when the achievement is given for an edit: up to 1000, without the pages
	 * whose first revision has its user hidden.
	 *
	 * @param int $actorId
	 * @return int
	 */
	private function countCreatedPages( int $actorId ): int {
		$dbr = $this->dbProvider->getReplicaDatabase();
		return $dbr->newSelectQueryBuilder()
			->select( '1' )
			->from( 'revision' )
			->where( [
				'rev_actor' => $actorId,
				'rev_parent_id' => 0,
				$dbr->bitAnd( 'rev_deleted', RevisionRecord::DELETED_USER ) .
					' != ' . RevisionRecord::DELETED_USER,
			] )
			->limit( 1000 )
			->caller( __METHOD__ )
			->fetchRowCount();
	}
}
