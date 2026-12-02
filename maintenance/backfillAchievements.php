<?php

namespace MediaWiki\Extension\AchievementBadges\Maintenance;

use Maintenance;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\User\UserIdentityValue;
use Wikimedia\Timestamp\ConvertibleTimestamp;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Gives achievements that users earned before the achievements existed, at the time they
 * earned them, found from past records:
 *
 * - move-page: the first page move in the move log
 * - upload-file: the first upload in the upload log
 * - come-back: the first edit after not editing for six months. Users who came back
 *   only to read cannot be found.
 *
 * The achievements are given without notifications.
 */
class BackfillAchievements extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Give achievements earned before they existed, found from past records' );
		$this->addOption( 'dry-run', 'Only list the achievements that would be given' );
		$this->setBatchSize( 200 );
		$this->requireExtension( 'AchievementBadges' );
	}

	public function execute() {
		$registry = $this->getConfig()->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		$found = [];
		if ( isset( $registry[Constants::ACHV_KEY_MOVE_PAGE] ) ) {
			$found[Constants::ACHV_KEY_MOVE_PAGE] = $this->findFirstLogEntries( 'move' );
		}
		if ( isset( $registry[Constants::ACHV_KEY_UPLOAD_FILE] ) ) {
			$found[Constants::ACHV_KEY_UPLOAD_FILE] = $this->findFirstLogEntries( 'upload' );
		}
		if ( isset( $registry[Constants::ACHV_KEY_COME_BACK] ) ) {
			$found[Constants::ACHV_KEY_COME_BACK] = $this->findComeBacks();
		}

		$dryRun = $this->hasOption( 'dry-run' );
		$manager = $this->getServiceContainer()->getService( 'AchievementBadgesAchievementManager' );
		$userNameUtils = $this->getServiceContainer()->getUserNameUtils();
		$total = 0;
		foreach ( $found as $key => $users ) {
			$earned = $this->getEarnedActors( $key );
			$count = 0;
			foreach ( $users as [ $userId, $userName, $timestamp ] ) {
				if ( isset( $earned[$userName] ) ) {
					continue;
				}
				// Old accounts can have names that are no longer valid, such as ones with a
				// namespace prefix. Logging for them fails, so leave them out.
				if ( !$userNameUtils->isValid( $userName ) ) {
					$this->output( "$userName $key: skipped, invalid user name\n" );
					continue;
				}
				$user = new UserIdentityValue( $userId, $userName );
				if ( !$manager->canEarn( $user ) ) {
					continue;
				}
				$this->output( "$userName $key: $timestamp\n" );
				$count++;
				if ( !$dryRun ) {
					$manager->award( $key, $user, $timestamp, false );
					if ( $count % $this->getBatchSize() === 0 ) {
						$this->waitForReplication();
					}
				}
			}
			$total += $count;
		}
		$this->output( $dryRun ?
			"$total achievements would be given.\n" :
			"Gave $total achievements.\n"
		);
	}

	/**
	 * @param string $logType
	 * @return array[] [ user id, user name, timestamp of the first entry ] for each user
	 */
	private function findFirstLogEntries( string $logType ): array {
		$dbr = $this->getReplicaDB();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'actor_user', 'actor_name', 'first' => 'MIN(log_timestamp)' ] )
			->from( 'logging' )
			->join( 'actor', null, 'actor_id = log_actor' )
			->where( [ 'log_type' => $logType, 'actor_user IS NOT NULL' ] )
			->groupBy( [ 'actor_user', 'actor_name' ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$users = [];
		foreach ( $rows as $row ) {
			$users[] = [ (int)$row->actor_user, $row->actor_name, $row->first ];
		}
		return $users;
	}

	/**
	 * @return array[] [ user id, user name, timestamp of the first edit after a break of
	 *  six months ] for each user who came back
	 */
	private function findComeBacks(): array {
		$dbr = $this->getReplicaDB();
		$actors = $dbr->newSelectQueryBuilder()
			->select( [ 'actor_id', 'actor_user', 'actor_name' ] )
			->from( 'actor' )
			->where( [ 'actor_user IS NOT NULL' ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$users = [];
		foreach ( $actors as $actor ) {
			$last = null;
			$lastId = 0;
			do {
				$revs = $dbr->newSelectQueryBuilder()
					->select( [ 'rev_id', 'rev_timestamp' ] )
					->from( 'revision' )
					->where( [ 'rev_actor' => $actor->actor_id ] )
					->andWhere( $last === null ? [] : [
						$dbr->buildComparison( '>', [
							'rev_timestamp' => $last,
							'rev_id' => $lastId,
						] )
					] )
					->orderBy( [ 'rev_timestamp', 'rev_id' ] )
					->limit( $this->getBatchSize() )
					->caller( __METHOD__ )
					->fetchResultSet();
				foreach ( $revs as $rev ) {
					if ( $last !== null &&
						(int)ConvertibleTimestamp::convert( TS_UNIX, $rev->rev_timestamp ) -
						(int)ConvertibleTimestamp::convert( TS_UNIX, $last ) >= Constants::COME_BACK_AWAY_SECONDS
					) {
						$users[] = [ (int)$actor->actor_user, $actor->actor_name, $rev->rev_timestamp ];
						continue 3;
					}
					$last = $rev->rev_timestamp;
					$lastId = (int)$rev->rev_id;
				}
			} while ( $revs->numRows() === $this->getBatchSize() );
		}
		return $users;
	}

	/**
	 * @param string $key
	 * @return true[] Names of the users who have the achievement as keys
	 */
	private function getEarnedActors( string $key ): array {
		$names = $this->getReplicaDB()->newSelectQueryBuilder()
			->select( 'actor_name' )
			->distinct()
			->from( 'logging' )
			->join( 'actor', null, 'actor_id = log_actor' )
			->where( [ 'log_type' => Constants::LOG_TYPE, 'log_action' => $key ] )
			->caller( __METHOD__ )
			->fetchFieldValues();
		return array_fill_keys( $names, true );
	}
}

$maintClass = BackfillAchievements::class;
require_once RUN_MAINTENANCE_IF_MAIN;
