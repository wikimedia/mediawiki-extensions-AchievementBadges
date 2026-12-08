<?php

namespace MediaWiki\Extension\AchievementBadges\Maintenance;

use Maintenance;
use MediaWiki\Extension\AchievementBadges\AchievementBackfiller;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Gives achievements earned before they existed, found from past records, without
 * notifications unless --notify is given. See AchievementBackfiller for what each achievement is found from.
 */
class BackfillAchievements extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Give achievements earned before they existed, found from past records' );
		$this->addOption( 'dry-run', 'Only list the achievements that would be given' );
		$this->addOption( 'notify', 'Notify the users of the achievements they are given' );
		$this->addOption( 'key', 'Only give this achievement. Can be repeated', false, true, false, true );
		$this->requireExtension( 'AchievementBadges' );
	}

	public function execute() {
		/** @var AchievementBackfiller $backfiller */
		$backfiller = $this->getServiceContainer()->getService( 'AchievementBadgesAchievementBackfiller' );
		$dryRun = $this->hasOption( 'dry-run' );
		$counts = $backfiller->backfill(
			$this->getOption( 'key' ),
			$dryRun,
			$this->hasOption( 'notify' ),
			function ( string $line ): void {
				$this->output( $line );
			}
		);
		$total = 0;
		foreach ( $counts as $key => $levels ) {
			$count = array_sum( $levels );
			$this->output( "$key: $count\n" );
			$total += $count;
		}
		$this->output( $dryRun ?
			"$total achievements would be given.\n" :
			"Gave $total achievements.\n"
		);
	}
}

$maintClass = BackfillAchievements::class;
require_once RUN_MAINTENANCE_IF_MAIN;
