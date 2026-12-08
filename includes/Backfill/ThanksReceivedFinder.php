<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use MediaWiki\User\UserIdentityLookup;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * be-thanked: the first entry in the thanks log that thanked the user
 */
class ThanksReceivedFinder implements AchievementFinder {
	public const SPEC = [
		'class' => self::class,
		'services' => [ 'ConnectionProvider', 'UserIdentityLookup' ],
	];

	private IConnectionProvider $dbProvider;
	private UserIdentityLookup $userIdentityLookup;

	public function __construct( IConnectionProvider $dbProvider, UserIdentityLookup $userIdentityLookup ) {
		$this->dbProvider = $dbProvider;
		$this->userIdentityLookup = $userIdentityLookup;
	}

	/** @inheritDoc */
	public function find( array $achievement ): array {
		$rows = $this->dbProvider->getReplicaDatabase()->newSelectQueryBuilder()
			->select( [ 'log_title', 'first' => 'MIN(log_timestamp)' ] )
			->from( 'logging' )
			->where( [ 'log_type' => 'thanks', 'log_namespace' => NS_USER ] )
			->groupBy( 'log_title' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$users = [];
		foreach ( $rows as $row ) {
			$user = $this->userIdentityLookup->getUserIdentityByName( str_replace( '_', ' ', $row->log_title ) );
			if ( $user && $user->isRegistered() ) {
				$users[] = [ $user->getId(), $user->getName(), $row->first ];
			}
		}
		return $users;
	}
}
