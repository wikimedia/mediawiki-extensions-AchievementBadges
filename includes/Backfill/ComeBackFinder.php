<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use MediaWiki\Extension\AchievementBadges\Constants;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * come-back: the first edit after not editing for six months. Users who came back only to
 * read cannot be found.
 */
class ComeBackFinder implements AchievementFinder {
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
		$users = [];
		foreach ( BackfillQueries::getRegisteredActors( $dbr ) as $actor ) {
			$last = null;
			foreach ( BackfillQueries::getEdits( $dbr, (int)$actor->actor_id ) as $rev ) {
				if ( $last !== null &&
					(int)ConvertibleTimestamp::convert( TS_UNIX, $rev->rev_timestamp ) -
					(int)ConvertibleTimestamp::convert( TS_UNIX, $last ) >= Constants::COME_BACK_AWAY_SECONDS
				) {
					$users[] = [ (int)$actor->actor_user, $actor->actor_name, $rev->rev_timestamp ];
					break;
				}
				$last = $rev->rev_timestamp;
			}
		}
		return $users;
	}
}
