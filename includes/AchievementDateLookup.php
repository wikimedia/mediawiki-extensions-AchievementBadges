<?php

namespace MediaWiki\Extension\AchievementBadges;

use DateTimeImmutable;
use MediaWiki\Revision\RevisionRecord;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Finds when a user actually reached a level of a stats achievement, so that a level
 * awarded late is recorded at the right time.
 */
class AchievementDateLookup {
	private IConnectionProvider $dbProvider;

	public function __construct( IConnectionProvider $dbProvider ) {
		$this->dbProvider = $dbProvider;
	}

	/**
	 * @param int $actorId
	 * @param int $n
	 * @return string|null Timestamp of the user's n-th edit, or null if it is not found,
	 *  for example because the page was deleted
	 */
	public function getNthEditTimestamp( int $actorId, int $n ): ?string {
		return $this->getNthRevisionTimestamp( $actorId, $n, [] );
	}

	/**
	 * @param int $actorId
	 * @param int $n
	 * @return string|null Timestamp of the n-th page the user created, or null if it is
	 *  not found
	 */
	public function getNthCreatedPageTimestamp( int $actorId, int $n ): ?string {
		$dbr = $this->dbProvider->getReplicaDatabase();
		return $this->getNthRevisionTimestamp( $actorId, $n, [
			'rev_parent_id' => 0,
			$dbr->bitAnd( 'rev_deleted', RevisionRecord::DELETED_USER ) . ' != ' .
				RevisionRecord::DELETED_USER,
		] );
	}

	/**
	 * @param string $registration Registration timestamp of the user
	 * @param int $years
	 * @return string Timestamp of the given anniversary of the registration
	 */
	public static function getAnniversaryTimestamp( string $registration, int $years ): string {
		$registered = ConvertibleTimestamp::convert( TS_UNIX, $registration );
		$registered = new DateTimeImmutable( "@$registered" );
		return ConvertibleTimestamp::convert(
			TS_MW,
			$registered->modify( "+$years years" )->format( 'U' )
		);
	}

	/**
	 * When the user first signed up. An account that other accounts were merged into
	 * (for example by the UserMerge extension) also holds the account creation log
	 * entries of those accounts, and the earliest of them counts as the registration.
	 *
	 * @param int $actorId
	 * @param string|null $registration Registration timestamp of the user
	 * @return string|null Timestamp in TS_MW, or null if it is unknown
	 */
	public function getFirstRegistration( int $actorId, ?string $registration ): ?string {
		$timestamps = [];
		if ( $registration ) {
			$timestamps[] = ConvertibleTimestamp::convert( TS_MW, $registration );
		}
		if ( $actorId !== 0 ) {
			$dbr = $this->dbProvider->getReplicaDatabase();
			$created = $dbr->newSelectQueryBuilder()
				->select( 'MIN(log_timestamp)' )
				->from( 'logging' )
				->where( [
					'log_type' => 'newusers',
					// Actions done by the new user itself, not 'create2' or 'byemail'
					// which another user does
					'log_action' => [ 'create', 'autocreate' ],
					'log_actor' => $actorId,
				] )
				->caller( __METHOD__ )
				->fetchField();
			if ( $created ) {
				$timestamps[] = ConvertibleTimestamp::convert( TS_MW, $created );
			}
		}
		return $timestamps ? min( $timestamps ) : null;
	}

	private function getNthRevisionTimestamp( int $actorId, int $n, array $conds ): ?string {
		if ( $actorId === 0 || $n < 1 ) {
			return null;
		}
		$dbr = $this->dbProvider->getReplicaDatabase();
		$timestamp = $dbr->newSelectQueryBuilder()
			->select( 'rev_timestamp' )
			->from( 'revision' )
			->where( [ 'rev_actor' => $actorId ] + $conds )
			->orderBy( [ 'rev_timestamp', 'rev_id' ] )
			->offset( $n - 1 )
			->limit( 1 )
			->caller( __METHOD__ )
			->fetchField();
		return $timestamp === false ? null : ConvertibleTimestamp::convert( TS_MW, $timestamp );
	}
}
