<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use MediaWiki\Extension\AchievementBadges\Constants;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * long-user-page: the first edit by the user that made their own user page longer than
 * Constants::LONG_USER_PAGE_BYTES
 */
class LongUserPageFinder implements AchievementFinder {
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
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'page_title', 'actor_user', 'actor_name', 'first' => 'MIN(rev_timestamp)' ] )
			->from( 'revision' )
			->join( 'page', null, 'page_id = rev_page' )
			->join( 'actor', null, 'actor_id = rev_actor' )
			->where( [
				'page_namespace' => NS_USER,
				'actor_user IS NOT NULL',
				$dbr->expr( 'rev_len', '>', Constants::LONG_USER_PAGE_BYTES ),
			] )
			->andWhere( BackfillQueries::getNotRevertConds( $dbr, 'rev_id' ) )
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
}
