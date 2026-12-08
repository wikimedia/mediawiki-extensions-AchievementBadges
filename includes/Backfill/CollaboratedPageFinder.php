<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use MediaWiki\Extension\AchievementBadges\CollaboratorLookup;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * collaborated-page: each level at the time a page the user created first had that many
 * other users editing it
 */
class CollaboratedPageFinder implements AchievementFinder {
	public const SPEC = [
		'class' => self::class,
		'services' => [ 'ConnectionProvider', 'AchievementBadgesCollaboratorLookup' ],
	];

	private IConnectionProvider $dbProvider;
	private CollaboratorLookup $collaboratorLookup;

	public function __construct( IConnectionProvider $dbProvider, CollaboratorLookup $collaboratorLookup ) {
		$this->dbProvider = $dbProvider;
		$this->collaboratorLookup = $collaboratorLookup;
	}

	/** @inheritDoc */
	public function find( array $achievement ): array {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$creators = $dbr->newSelectQueryBuilder()
			->select( [ 'actor_id', 'actor_user', 'actor_name' ] )
			->distinct()
			->from( 'revision' )
			->join( 'actor', null, 'actor_id = rev_actor' )
			->where( [ 'rev_parent_id' => 0, $dbr->expr( 'actor_user', '!=', null ) ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$users = [];
		foreach ( $creators as $creator ) {
			$collaborations = $this->collaboratorLookup->getCollaborations( (int)$creator->actor_id );
			$max = CollaboratorLookup::getMaxCollaborators( $collaborations );
			if ( $max === 0 ) {
				continue;
			}
			$users[] = [
				(int)$creator->actor_user,
				$creator->actor_name,
				$max,
				static fn ( int $threshold ) =>
					CollaboratorLookup::getNthCollaboratorTimestamp( $collaborations, $threshold ),
			];
		}
		return $users;
	}
}
