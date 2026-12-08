<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use DateTimeImmutable;
use MediaWiki\Extension\AchievementBadges\AchievementDateLookup;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * anniversary: each anniversary of the registration until today
 */
class AnniversaryFinder implements AchievementFinder {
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
		$now = new DateTimeImmutable( '@' . ConvertibleTimestamp::time() );
		$users = [];
		foreach ( BackfillQueries::getUsers( $this->dbProvider->getReplicaDatabase() ) as $row ) {
			$registration = $dateLookup->getFirstRegistration( (int)$row->actor_id, $row->user_registration );
			if ( $registration === null ) {
				continue;
			}
			$registered = new DateTimeImmutable( '@' . ConvertibleTimestamp::convert( TS_UNIX, $registration ) );
			$years = $registered->diff( $now )->y;
			if ( $years >= 1 ) {
				$users[] = [
					(int)$row->user_id,
					$row->user_name,
					$years,
					static fn ( int $threshold ) =>
						AchievementDateLookup::getAnniversaryTimestamp( $registration, $threshold ),
				];
			}
		}
		return $users;
	}
}
