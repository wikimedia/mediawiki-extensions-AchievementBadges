<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

use Generator;
use MediaWiki\ChangeTags\ChangeTags;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Queries that several finders share
 */
class BackfillQueries {
	public const BATCH_SIZE = 200;

	/**
	 * Reverts do not count, as when the achievements are given for an edit.
	 *
	 * @param IReadableDatabase $dbr
	 * @param string $revIdField
	 * @return string[] Conditions that leave out the revisions tagged as reverts
	 */
	public static function getNotRevertConds( IReadableDatabase $dbr, string $revIdField ): array {
		$tagged = $dbr->newSelectQueryBuilder()
			->select( '1' )
			->from( 'change_tag' )
			->join( 'change_tag_def', null, 'ctd_id = ct_tag_id' )
			->where( [ 'ctd_name' => ChangeTags::REVERT_TAGS, "ct_rev_id = $revIdField" ] )
			->caller( __METHOD__ )
			->getSQL();
		return [ "NOT EXISTS ($tagged)" ];
	}

	/**
	 * @param IReadableDatabase $dbr
	 * @return Generator<\stdClass> Rows with user_id, user_name, user_registration,
	 *  user_editcount and actor_id (null when the user has no actor) for every account
	 */
	public static function getUsers( IReadableDatabase $dbr ): Generator {
		$lastId = 0;
		do {
			$rows = $dbr->newSelectQueryBuilder()
				->select( [ 'user_id', 'user_name', 'user_registration', 'user_editcount', 'actor_id' ] )
				->from( 'user' )
				->leftJoin( 'actor', null, 'actor_user = user_id' )
				->where( $dbr->expr( 'user_id', '>', $lastId ) )
				->orderBy( 'user_id' )
				->limit( self::BATCH_SIZE )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $rows as $row ) {
				$lastId = (int)$row->user_id;
				yield $row;
			}
		} while ( $rows->numRows() === self::BATCH_SIZE );
	}

	/**
	 * @param IReadableDatabase $dbr
	 * @return Generator<\stdClass> Rows with actor_id, actor_user and actor_name for every
	 *  registered user
	 */
	public static function getRegisteredActors( IReadableDatabase $dbr ): Generator {
		yield from $dbr->newSelectQueryBuilder()
			->select( [ 'actor_id', 'actor_user', 'actor_name' ] )
			->from( 'actor' )
			->where( [ 'actor_user IS NOT NULL' ] )
			->caller( __METHOD__ )
			->fetchResultSet();
	}

	/**
	 * @param IReadableDatabase $dbr
	 * @param int $actorId
	 * @param array $conds More conditions on the revisions
	 * @return Generator<\stdClass> Rows with rev_id and rev_timestamp for every edit of the
	 *  actor, oldest first
	 */
	public static function getEdits( IReadableDatabase $dbr, int $actorId, array $conds = [] ): Generator {
		$last = null;
		$lastId = 0;
		do {
			$revs = $dbr->newSelectQueryBuilder()
				->select( [ 'rev_id', 'rev_timestamp' ] )
				->from( 'revision' )
				->where( [ 'rev_actor' => $actorId ] )
				->andWhere( $conds )
				->andWhere( $last === null ? [] : [
					$dbr->buildComparison( '>', [
						'rev_timestamp' => $last,
						'rev_id' => $lastId,
					] )
				] )
				->orderBy( [ 'rev_timestamp', 'rev_id' ] )
				->limit( self::BATCH_SIZE )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $revs as $rev ) {
				$last = $rev->rev_timestamp;
				$lastId = (int)$rev->rev_id;
				yield $rev;
			}
		} while ( $revs->numRows() === self::BATCH_SIZE );
	}
}
