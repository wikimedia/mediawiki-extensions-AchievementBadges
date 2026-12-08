<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use Wikimedia\Rdbms\IConnectionProvider;

/**
 * The first entry the user made in a log, such as the thanks, move or upload log
 */
class FirstLogEntryFinder implements AchievementFinder {
	private IConnectionProvider $dbProvider;
	private string $logType;

	/**
	 * @param string $logType
	 * @return array ObjectFactory spec
	 */
	public static function spec( string $logType ): array {
		return [
			'class' => self::class,
			'services' => [ 'ConnectionProvider' ],
			'args' => [ $logType ],
		];
	}

	public function __construct( IConnectionProvider $dbProvider, string $logType ) {
		$this->dbProvider = $dbProvider;
		$this->logType = $logType;
	}

	/** @inheritDoc */
	public function find( array $achievement ): array {
		$rows = $this->dbProvider->getReplicaDatabase()->newSelectQueryBuilder()
			->select( [ 'actor_user', 'actor_name', 'first' => 'MIN(log_timestamp)' ] )
			->from( 'logging' )
			->join( 'actor', null, 'actor_id = log_actor' )
			->where( [ 'log_type' => $this->logType, 'actor_user IS NOT NULL' ] )
			->groupBy( [ 'actor_user', 'actor_name' ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$users = [];
		foreach ( $rows as $row ) {
			$users[] = [ (int)$row->actor_user, $row->actor_name, $row->first ];
		}
		return $users;
	}
}
