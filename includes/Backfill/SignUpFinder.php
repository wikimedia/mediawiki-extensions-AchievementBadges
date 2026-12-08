<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use MediaWiki\Extension\AchievementBadges\AchievementDateLookup;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * sign-up: the registration, or the earliest account creation of merged accounts
 */
class SignUpFinder implements AchievementFinder {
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
			$registration = $dateLookup->getFirstRegistration( (int)$row->actor_id, $row->user_registration );
			if ( $registration !== null ) {
				$users[] = [ (int)$row->user_id, $row->user_name, $registration ];
			}
		}
		return $users;
	}
}
