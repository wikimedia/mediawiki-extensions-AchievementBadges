<?php

namespace MediaWiki\Extension\AchievementBadges\Maintenance;

use DateTimeImmutable;
use Maintenance;
use MediaWiki\Extension\AchievementBadges\AchievementDateLookup;
use MediaWiki\Extension\AchievementBadges\CollaboratorLookup;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Logging\LogPage;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\Utils\MWTimestamp;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Gives achievements that users earned before the achievements existed, or that would
 * otherwise be given only on their next visit or edit, at the time they earned them,
 * found from past records:
 *
 * - sign-up: the registration
 * - anniversary: each anniversary of the registration until today
 * - edit-page: the n-th edit for each level
 * - create-page: the n-th page the user created for each level
 * - edit-size: the first edit that added as many bytes as each level
 * - long-user-page: the first edit by the user that made their own user page longer
 *   than 500 bytes
 * - contribs-*: the first edit on each day of the week, in the user's time zone of today,
 *   not counting the day of the first edit
 * - thanks and be-thanked: the first entry in the thanks log
 * - move-page: the first page move in the move log
 * - upload-file: the first upload in the upload log
 * - come-back: the first edit after not editing for six months. Users who came back
 *   only to read cannot be found.
 * - collaborated-page: each level at the time a page the user created first had that
 *   many other users editing it
 *
 * Reverts do not count, as when the achievements are given for an edit. Levels that the
 * user already has are left as they are, and only the missing levels are added.
 *
 * The achievements are given without notifications.
 */
class BackfillAchievements extends Maintenance {

	/** Bytes a user page must be longer than for the long-user-page achievement */
	private const LONG_USER_PAGE_BYTES = 500;

	private const WEEKDAYS = [
		Constants::ACHV_KEY_CONTRIBS_SUNDAY,
		Constants::ACHV_KEY_CONTRIBS_MONDAY,
		Constants::ACHV_KEY_CONTRIBS_TUESDAY,
		Constants::ACHV_KEY_CONTRIBS_WEDNESDAY,
		Constants::ACHV_KEY_CONTRIBS_THURSDAY,
		Constants::ACHV_KEY_CONTRIBS_FRIDAY,
		Constants::ACHV_KEY_CONTRIBS_SATURDAY,
	];

	private const REVERT_TAGS = [ 'mw-rollback', 'mw-undo', 'mw-manual-revert' ];

	private AchievementDateLookup $dateLookup;

	/** @var int[]|null */
	private ?array $revertTagIds = null;

	private int $given = 0;

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Give achievements earned before they existed, found from past records' );
		$this->addOption( 'dry-run', 'Only list the achievements that would be given' );
		$this->setBatchSize( 200 );
		$this->requireExtension( 'AchievementBadges' );
	}

	public function execute() {
		$this->dateLookup = new AchievementDateLookup(
			$this->getServiceContainer()->getConnectionProvider()
		);
		$this->revertTagIds = null;
		$this->given = 0;
		$registry = $this->getConfig()->get( Constants::CONFIG_KEY_ACHIEVEMENTS );

		$found = [];
		$foundStats = [];
		$this->findFromUsers( $registry, $found, $foundStats );
		if ( isset( $registry[Constants::ACHV_KEY_EDIT_SIZE] ) ) {
			$foundStats[Constants::ACHV_KEY_EDIT_SIZE] = $this->findEditSizes(
				$registry[Constants::ACHV_KEY_EDIT_SIZE]['thresholds']
			);
		}
		if ( isset( $registry[Constants::ACHV_KEY_LONG_USER_PAGE] ) ) {
			$found[Constants::ACHV_KEY_LONG_USER_PAGE] = $this->findLongUserPages();
		}
		$weekdays = array_values( array_filter(
			self::WEEKDAYS,
			static fn ( $key ) => isset( $registry[$key] )
		) );
		if ( $weekdays ) {
			$found += $this->findWeekdayEdits( $weekdays );
		}
		if ( isset( $registry[Constants::ACHV_KEY_THANKS] ) ) {
			$found[Constants::ACHV_KEY_THANKS] = $this->findFirstLogEntries( 'thanks' );
		}
		if ( isset( $registry[Constants::ACHV_KEY_BE_THANKED] ) ) {
			$found[Constants::ACHV_KEY_BE_THANKED] = $this->findFirstThanksReceived();
		}
		if ( isset( $registry[Constants::ACHV_KEY_MOVE_PAGE] ) ) {
			$found[Constants::ACHV_KEY_MOVE_PAGE] = $this->findFirstLogEntries( 'move' );
		}
		if ( isset( $registry[Constants::ACHV_KEY_UPLOAD_FILE] ) ) {
			$found[Constants::ACHV_KEY_UPLOAD_FILE] = $this->findFirstLogEntries( 'upload' );
		}
		if ( isset( $registry[Constants::ACHV_KEY_COME_BACK] ) ) {
			$found[Constants::ACHV_KEY_COME_BACK] = $this->findComeBacks();
		}
		if ( isset( $registry[Constants::ACHV_KEY_COLLABORATED_PAGE] ) ) {
			$foundStats[Constants::ACHV_KEY_COLLABORATED_PAGE] = $this->findCollaboratedPages();
		}

		$dryRun = $this->hasOption( 'dry-run' );
		$counts = [];
		foreach ( $found as $key => $users ) {
			$counts[$key] = $this->giveInstant( $key, $users, $dryRun );
		}
		foreach ( $foundStats as $key => $users ) {
			$counts[$key] = $this->giveStats( $key, $registry[$key]['thresholds'], $users, $dryRun );
		}
		$total = 0;
		foreach ( $counts as $key => $count ) {
			$this->output( "$key: $count\n" );
			$total += $count;
		}
		$this->output( $dryRun ?
			"$total achievements would be given.\n" :
			"Gave $total achievements.\n"
		);
	}

	/**
	 * @param string $key
	 * @param array[] $users [ user id, user name, timestamp ] for each user
	 * @param bool $dryRun
	 * @return int Number of achievements given
	 */
	private function giveInstant( string $key, array $users, bool $dryRun ): int {
		$manager = $this->getServiceContainer()->getService( 'AchievementBadgesAchievementManager' );
		$earned = $this->getEarnedCounts( $key );
		$count = 0;
		foreach ( $users as [ $userId, $userName, $timestamp ] ) {
			if ( isset( $earned[$userName] ) ) {
				continue;
			}
			$user = $this->getUserThatCanEarn( $key, $userId, $userName );
			if ( !$user ) {
				continue;
			}
			$this->output( "$userName $key: $timestamp\n" );
			$count++;
			if ( !$dryRun ) {
				$manager->award( $key, $user, $timestamp, false );
				$this->countGiven();
			}
		}
		return $count;
	}

	/**
	 * @param string $key
	 * @param int[] $thresholds
	 * @param array[] $users [ user id, user name, value, timestamp getter ] for each user.
	 *  The getter returns when the user reached the given threshold, or null if it is not
	 *  known.
	 * @param bool $dryRun
	 * @return int Number of levels given
	 */
	private function giveStats( string $key, array $thresholds, array $users, bool $dryRun ): int {
		$manager = $this->getServiceContainer()->getService( 'AchievementBadgesAchievementManager' );
		$earned = $this->getEarnedCounts( $key );
		$count = 0;
		$numThresholds = count( $thresholds );
		foreach ( $users as [ $userId, $userName, $value, $getTimestamp ] ) {
			$first = $earned[$userName] ?? 0;
			if ( $first >= $numThresholds || $value < $thresholds[$first] ) {
				continue;
			}
			$user = $this->getUserThatCanEarn( $key, $userId, $userName );
			if ( !$user ) {
				continue;
			}
			$levels = [];
			for ( $i = $first; $i < $numThresholds && $value >= $thresholds[$i]; $i++ ) {
				$timestamp = $getTimestamp( $thresholds[$i] );
				if ( $timestamp === null ) {
					$this->output( "$userName $key-$i: skipped, the date is not known\n" );
					break;
				}
				$timestamp = ConvertibleTimestamp::convert( TS_MW, $timestamp );
				$this->output( "$userName $key-$i: $timestamp\n" );
				$levels[$thresholds[$i]] = $timestamp;
			}
			if ( !$levels ) {
				continue;
			}
			$count += count( $levels );
			if ( !$dryRun ) {
				$manager->awardForStats(
					$key,
					$user,
					array_key_last( $levels ),
					static fn ( int $threshold ) => $levels[$threshold] ?? $getTimestamp( $threshold ),
					false
				);
				$this->countGiven();
			}
		}
		return $count;
	}

	/**
	 * @return array[] [ user id, user name, the largest number of other users who edited one
	 *  page the user created, timestamp getter ] for each user who created a page
	 */
	private function findCollaboratedPages(): array {
		/** @var CollaboratorLookup $lookup */
		$lookup = $this->getServiceContainer()->getService( 'AchievementBadgesCollaboratorLookup' );
		$dbr = $this->getReplicaDB();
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
			$collaborations = $lookup->getCollaborations( (int)$creator->actor_id );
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

	private function getUserThatCanEarn( string $key, int $userId, string $userName ): ?UserIdentityValue {
		// Old accounts can have names that are no longer valid, such as ones with a
		// namespace prefix. Logging for them fails, so leave them out.
		if ( !$this->getServiceContainer()->getUserNameUtils()->isValid( $userName ) ) {
			$this->output( "$userName $key: skipped, invalid user name\n" );
			return null;
		}
		$user = new UserIdentityValue( $userId, $userName );
		$manager = $this->getServiceContainer()->getService( 'AchievementBadgesAchievementManager' );
		return $manager->canEarn( $user ) ? $user : null;
	}

	private function countGiven(): void {
		$this->given++;
		if ( $this->given % $this->getBatchSize() === 0 ) {
			$this->waitForReplication();
		}
	}

	/**
	 * Finds the achievements that every account has from its registration and edit count.
	 *
	 * @param array $registry
	 * @param array[] &$found
	 * @param array[] &$foundStats
	 */
	private function findFromUsers( array $registry, array &$found, array &$foundStats ): void {
		$signUp = isset( $registry[Constants::ACHV_KEY_SIGN_UP] );
		$anniversary = isset( $registry[Constants::ACHV_KEY_ANNIVERSARY] );
		$editPage = isset( $registry[Constants::ACHV_KEY_EDIT_PAGE] );
		$createPage = isset( $registry[Constants::ACHV_KEY_CREATE_PAGE] );
		if ( !$signUp && !$anniversary && !$editPage && !$createPage ) {
			return;
		}
		$now = new DateTimeImmutable( '@' . ConvertibleTimestamp::time() );
		$dbr = $this->getReplicaDB();
		$lastId = 0;
		do {
			$rows = $dbr->newSelectQueryBuilder()
				->select( [ 'user_id', 'user_name', 'user_registration', 'user_editcount', 'actor_id' ] )
				->from( 'user' )
				->leftJoin( 'actor', null, 'actor_user = user_id' )
				->where( $dbr->expr( 'user_id', '>', $lastId ) )
				->orderBy( 'user_id' )
				->limit( $this->getBatchSize() )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $rows as $row ) {
				$lastId = (int)$row->user_id;
				$userId = (int)$row->user_id;
				$actorId = (int)$row->actor_id;
				$registration = $this->dateLookup->getFirstRegistration(
					$actorId,
					$row->user_registration
				);
				if ( $registration !== null ) {
					if ( $signUp ) {
						$found[Constants::ACHV_KEY_SIGN_UP][] = [ $userId, $row->user_name, $registration ];
					}
					$registered = new DateTimeImmutable(
						'@' . ConvertibleTimestamp::convert( TS_UNIX, $registration )
					);
					$years = $registered->diff( $now )->y;
					if ( $anniversary && $years >= 1 ) {
						$foundStats[Constants::ACHV_KEY_ANNIVERSARY][] = [
							$userId,
							$row->user_name,
							$years,
							static fn ( int $threshold ) => AchievementDateLookup::getAnniversaryTimestamp(
								$registration,
								$threshold
							),
						];
					}
				}
				if ( $actorId === 0 ) {
					continue;
				}
				if ( $editPage && (int)$row->user_editcount > 0 ) {
					$foundStats[Constants::ACHV_KEY_EDIT_PAGE][] = [
						$userId,
						$row->user_name,
						(int)$row->user_editcount,
						fn ( int $threshold ) => $this->dateLookup->getNthEditTimestamp( $actorId, $threshold ) ??
							$this->getNthEditIncludingDeleted( $actorId, $threshold ),
					];
				}
				if ( $createPage ) {
					$created = $this->countCreatedPages( $actorId );
					if ( $created > 0 ) {
						$foundStats[Constants::ACHV_KEY_CREATE_PAGE][] = [
							$userId,
							$row->user_name,
							$created,
							fn ( int $threshold ) =>
								$this->dateLookup->getNthCreatedPageTimestamp( $actorId, $threshold ),
						];
					}
				}
			}
		} while ( $rows->numRows() === $this->getBatchSize() );
	}

	/**
	 * The edit count also counts edits on pages that were deleted later.
	 *
	 * @param int $actorId
	 * @param int $n
	 * @return string|null Timestamp of the n-th edit among the edits that stay and the
	 *  deleted ones
	 */
	private function getNthEditIncludingDeleted( int $actorId, int $n ): ?string {
		$dbr = $this->getReplicaDB();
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

	/**
	 * Counts as when the achievement is given for an edit: up to 1000, without the pages
	 * whose first revision has its user hidden.
	 *
	 * @param int $actorId
	 * @return int
	 */
	private function countCreatedPages( int $actorId ): int {
		$dbr = $this->getReplicaDB();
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

	/**
	 * @param int[] $thresholds
	 * @return array[] [ user id, user name, largest threshold reached, timestamp getter ]
	 *  for each user
	 */
	private function findEditSizes( array $thresholds ): array {
		$dbr = $this->getReplicaDB();
		$reached = [];
		foreach ( $thresholds as $threshold ) {
			$rows = $dbr->newSelectQueryBuilder()
				->select( [ 'actor_user', 'actor_name', 'first' => 'MIN(r.rev_timestamp)' ] )
				->from( 'revision', 'r' )
				->leftJoin( 'revision', 'p', 'p.rev_id = r.rev_parent_id' )
				->join( 'actor', null, 'actor_id = r.rev_actor' )
				->where( [ 'actor_user IS NOT NULL' ] )
				->andWhere(
					'(r.rev_parent_id = 0 AND r.rev_len >= ' . $threshold . ') OR ' .
					// Added bytes. The lengths are unsigned, so do not subtract them.
					'(p.rev_len IS NOT NULL AND r.rev_len >= p.rev_len + ' . $threshold . ')'
				)
				->andWhere( $this->getNotRevertConds( $dbr, 'r.rev_id' ) )
				->groupBy( [ 'actor_user', 'actor_name' ] )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $rows as $row ) {
				$reached[(int)$row->actor_user]['name'] = $row->actor_name;
				$reached[(int)$row->actor_user]['levels'][$threshold] = $row->first;
			}
		}
		$users = [];
		foreach ( $reached as $userId => [ 'name' => $name, 'levels' => $levels ] ) {
			$users[] = [
				$userId,
				$name,
				max( array_keys( $levels ) ),
				static fn ( int $threshold ) => $levels[$threshold] ?? null,
			];
		}
		return $users;
	}

	/**
	 * @return array[] [ user id, user name, timestamp ] for each user
	 */
	private function findLongUserPages(): array {
		$dbr = $this->getReplicaDB();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'page_title', 'actor_user', 'actor_name', 'first' => 'MIN(rev_timestamp)' ] )
			->from( 'revision' )
			->join( 'page', null, 'page_id = rev_page' )
			->join( 'actor', null, 'actor_id = rev_actor' )
			->where( [
				'page_namespace' => NS_USER,
				'actor_user IS NOT NULL',
				$dbr->expr( 'rev_len', '>', self::LONG_USER_PAGE_BYTES ),
			] )
			->andWhere( $this->getNotRevertConds( $dbr, 'rev_id' ) )
			->groupBy( [ 'page_title', 'actor_user', 'actor_name' ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$users = [];
		foreach ( $rows as $row ) {
			// Only the user's own user page, not a subpage or the page of another user
			if ( $row->page_title === str_replace( ' ', '_', $row->actor_name ) ) {
				$users[] = [ (int)$row->actor_user, $row->actor_name, $row->first ];
			}
		}
		return $users;
	}

	/**
	 * @param string[] $keys Keys of the weekday achievements to find
	 * @return array[] For each key, [ user id, user name, timestamp ] for each user
	 */
	private function findWeekdayEdits( array $keys ): array {
		$dbr = $this->getReplicaDB();
		$userEditTracker = $this->getServiceContainer()->getUserEditTracker();
		$notRevert = $this->getNotRevertConds( $dbr, 'rev_id' );
		$actors = $dbr->newSelectQueryBuilder()
			->select( [ 'actor_id', 'actor_user', 'actor_name' ] )
			->from( 'actor' )
			->where( [ 'actor_user IS NOT NULL' ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		$found = array_fill_keys( $keys, [] );
		foreach ( $actors as $actor ) {
			$user = new UserIdentityValue( (int)$actor->actor_user, $actor->actor_name );
			$firstEdit = $userEditTracker->getFirstEditTimestamp( $user );
			if ( $firstEdit === false ) {
				continue;
			}
			$firstEdit = MWTimestamp::getInstance( $firstEdit );
			$firstEdit->offsetForUser( $user );
			$firstDay = $firstEdit->format( 'Ymd' );
			$missing = array_flip( $keys );
			$last = null;
			$lastId = 0;
			do {
				$revs = $dbr->newSelectQueryBuilder()
					->select( [ 'rev_id', 'rev_timestamp' ] )
					->from( 'revision' )
					->where( [ 'rev_actor' => $actor->actor_id ] )
					->andWhere( $notRevert )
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
					$last = $rev->rev_timestamp;
					$lastId = (int)$rev->rev_id;
					$timestamp = MWTimestamp::getInstance( $rev->rev_timestamp );
					$timestamp->offsetForUser( $user );
					if ( $timestamp->format( 'Ymd' ) === $firstDay ) {
						continue;
					}
					$key = self::WEEKDAYS[(int)$timestamp->format( 'w' )];
					if ( isset( $missing[$key] ) ) {
						$found[$key][] = [ $user->getId(), $user->getName(), $rev->rev_timestamp ];
						unset( $missing[$key] );
						if ( !$missing ) {
							continue 3;
						}
					}
				}
			} while ( $revs->numRows() === $this->getBatchSize() );
		}
		return $found;
	}

	/**
	 * @return array[] [ user id, user name, timestamp of the first thanks ] for each user
	 *  who was thanked
	 */
	private function findFirstThanksReceived(): array {
		$rows = $this->getReplicaDB()->newSelectQueryBuilder()
			->select( [ 'log_title', 'first' => 'MIN(log_timestamp)' ] )
			->from( 'logging' )
			->where( [ 'log_type' => 'thanks', 'log_namespace' => NS_USER ] )
			->groupBy( 'log_title' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$userIdentityLookup = $this->getServiceContainer()->getUserIdentityLookup();
		$users = [];
		foreach ( $rows as $row ) {
			$user = $userIdentityLookup->getUserIdentityByName( str_replace( '_', ' ', $row->log_title ) );
			if ( $user && $user->isRegistered() ) {
				$users[] = [ $user->getId(), $user->getName(), $row->first ];
			}
		}
		return $users;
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
	 * @param IReadableDatabase $dbr
	 * @param string $revIdField
	 * @return string[] Conditions that leave out the revisions tagged as reverts
	 */
	private function getNotRevertConds( IReadableDatabase $dbr, string $revIdField ): array {
		if ( $this->revertTagIds === null ) {
			$this->revertTagIds = array_map( 'intval', $dbr->newSelectQueryBuilder()
				->select( 'ctd_id' )
				->from( 'change_tag_def' )
				->where( [ 'ctd_name' => self::REVERT_TAGS ] )
				->caller( __METHOD__ )
				->fetchFieldValues() );
		}
		if ( !$this->revertTagIds ) {
			return [];
		}
		$tagged = $dbr->newSelectQueryBuilder()
			->select( '1' )
			->from( 'change_tag' )
			->where( [ 'ct_tag_id' => $this->revertTagIds, "ct_rev_id = $revIdField" ] )
			->caller( __METHOD__ )
			->getSQL();
		return [ "NOT EXISTS ($tagged)" ];
	}

	/**
	 * @param string $key
	 * @return int[] Number of levels each user has, keyed by user name. 1 for an instant
	 *  achievement.
	 */
	private function getEarnedCounts( string $key ): array {
		$dbr = $this->getReplicaDB();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'actor_name', 'earned' => 'COUNT(*)' ] )
			->from( 'logging' )
			->join( 'actor', null, 'actor_id = log_actor' )
			->where( [
				'log_type' => Constants::LOG_TYPE,
				'log_action' => $key,
				$dbr->bitAnd( 'log_deleted', LogPage::DELETED_ACTION | LogPage::DELETED_USER ) . ' = 0',
			] )
			->groupBy( 'actor_name' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$earned = [];
		foreach ( $rows as $row ) {
			$earned[$row->actor_name] = (int)$row->earned;
		}
		return $earned;
	}
}

$maintClass = BackfillAchievements::class;
require_once RUN_MAINTENANCE_IF_MAIN;
