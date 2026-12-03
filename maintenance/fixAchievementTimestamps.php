<?php

namespace MediaWiki\Extension\AchievementBadges\Maintenance;

use LogEntryBase;
use Maintenance;
use MediaWiki\Extension\AchievementBadges\AchievementDateLookup;
use MediaWiki\Extension\AchievementBadges\Constants;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Moves achievements that were recorded later than they were earned to the time they
 * were earned: the sign-up achievement of accounts older than it, and levels of the edit
 * count, page creation and anniversary achievements that were awarded at once. The sign-up
 * and anniversaries count from the earliest registration of the accounts merged into the user.
 * An achievement is only moved earlier, never later.
 */
class FixAchievementTimestamps extends Maintenance {

	private const KEYS = [
		Constants::ACHV_KEY_SIGN_UP,
		Constants::ACHV_KEY_EDIT_PAGE,
		Constants::ACHV_KEY_CREATE_PAGE,
		Constants::ACHV_KEY_ANNIVERSARY,
	];

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Record achievements at the time they were earned' );
		$this->addOption( 'dry-run', 'Only list the changes' );
		$this->setBatchSize( 200 );
		$this->requireExtension( 'AchievementBadges' );
	}

	public function execute() {
		$dryRun = $this->hasOption( 'dry-run' );
		$registry = $this->getConfig()->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		$dateLookup = new AchievementDateLookup( $this->getServiceContainer()->getConnectionProvider() );
		$dbr = $this->getReplicaDB();
		$dbw = $this->getPrimaryDB();

		$lastId = 0;
		$fixed = 0;
		do {
			$rows = $dbr->newSelectQueryBuilder()
				->select( [
					'log_id', 'log_action', 'log_params', 'log_timestamp', 'log_actor',
					'actor_name', 'user_registration'
				] )
				->from( 'logging' )
				->join( 'actor', null, 'actor_id = log_actor' )
				->join( 'user', null, 'user_id = actor_user' )
				->where( [
					'log_type' => Constants::LOG_TYPE,
					'log_action' => self::KEYS,
					'log_id > ' . $lastId,
				] )
				->orderBy( 'log_id' )
				->limit( $this->getBatchSize() )
				->caller( __METHOD__ )
				->fetchResultSet();

			foreach ( $rows as $row ) {
				$lastId = (int)$row->log_id;
				$key = $row->log_action;
				$params = LogEntryBase::extractParams( $row->log_params );
				$index = $params['5::index'] ?? null;
				$threshold = $index === null ? null : ( $registry[$key]['thresholds'][$index] ?? null );
				$registration = $dateLookup->getFirstRegistration(
					(int)$row->log_actor,
					$row->user_registration
				);

				$earned = null;
				if ( $key === Constants::ACHV_KEY_SIGN_UP ) {
					$earned = $registration;
				} elseif ( $threshold === null ) {
					continue;
				} elseif ( $key === Constants::ACHV_KEY_ANNIVERSARY ) {
					$earned = $registration ?
						AchievementDateLookup::getAnniversaryTimestamp( $registration, $threshold ) :
						null;
				} elseif ( $key === Constants::ACHV_KEY_EDIT_PAGE ) {
					$earned = $dateLookup->getNthEditTimestamp( (int)$row->log_actor, $threshold );
				} elseif ( $key === Constants::ACHV_KEY_CREATE_PAGE ) {
					$earned = $dateLookup->getNthCreatedPageTimestamp( (int)$row->log_actor, $threshold );
				}
				if ( $earned === null || $earned >= $row->log_timestamp ) {
					continue;
				}

				$this->output( "{$row->log_id} {$row->actor_name} $key" .
					( $index === null ? '' : "-$index" ) .
					": {$row->log_timestamp} -> $earned\n" );
				$fixed++;
				if ( !$dryRun ) {
					$dbw->newUpdateQueryBuilder()
						->update( 'logging' )
						->set( [ 'log_timestamp' => $dbw->timestamp( $earned ) ] )
						->where( [ 'log_id' => $row->log_id ] )
						->caller( __METHOD__ )
						->execute();
				}
			}
			$this->waitForReplication();
		} while ( $rows->numRows() === $this->getBatchSize() );

		$this->output( $dryRun ? "$fixed achievements would be moved.\n" : "Moved $fixed achievements.\n" );
	}
}

$maintClass = FixAchievementTimestamps::class;
require_once RUN_MAINTENANCE_IF_MAIN;
