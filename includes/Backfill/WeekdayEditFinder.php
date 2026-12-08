<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use MediaWiki\User\UserEditTracker;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\Utils\MWTimestamp;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * contribs-*: the first edit on a day of the week, in the user's time zone of today, not
 * counting the day of the first edit
 */
class WeekdayEditFinder implements AchievementFinder {
	private IConnectionProvider $dbProvider;
	private UserEditTracker $userEditTracker;
	private int $day;

	/**
	 * @param int $day Day of the week, from Sunday (0) to Saturday (6)
	 * @return array ObjectFactory spec
	 */
	public static function spec( int $day ): array {
		return [
			'class' => self::class,
			'services' => [ 'ConnectionProvider', 'UserEditTracker' ],
			'args' => [ $day ],
		];
	}

	public function __construct( IConnectionProvider $dbProvider, UserEditTracker $userEditTracker, int $day ) {
		$this->dbProvider = $dbProvider;
		$this->userEditTracker = $userEditTracker;
		$this->day = $day;
	}

	/** @inheritDoc */
	public function find( array $achievement ): array {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$notRevert = BackfillQueries::getNotRevertConds( $dbr, 'rev_id' );
		$users = [];
		foreach ( BackfillQueries::getRegisteredActors( $dbr ) as $actor ) {
			$user = new UserIdentityValue( (int)$actor->actor_user, $actor->actor_name );
			$firstEdit = $this->userEditTracker->getFirstEditTimestamp( $user );
			if ( $firstEdit === false ) {
				continue;
			}
			$firstEdit = MWTimestamp::getInstance( $firstEdit );
			$firstEdit->offsetForUser( $user );
			$firstDay = $firstEdit->format( 'Ymd' );
			foreach ( BackfillQueries::getEdits( $dbr, (int)$actor->actor_id, $notRevert ) as $rev ) {
				$timestamp = MWTimestamp::getInstance( $rev->rev_timestamp );
				$timestamp->offsetForUser( $user );
				if ( $timestamp->format( 'Ymd' ) !== $firstDay && (int)$timestamp->format( 'w' ) === $this->day ) {
					$users[] = [ $user->getId(), $user->getName(), $rev->rev_timestamp ];
					break;
				}
			}
		}
		return $users;
	}
}
