<?php

namespace MediaWiki\Extension\AchievementBadges;

use MediaWiki\ChangeTags\ChangeTags;
use MediaWiki\ChangeTags\ChangeTagsStore;
use MediaWiki\Permissions\GroupPermissionsLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\User\TempUser\TempUserConfig;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Finds how many other users edited the pages a user created.
 *
 * A page counts if the user made its first revision and it is a content page that is not
 * a redirect. Edits by the creator, anonymous users, temporary accounts and bots do not
 * count, nor do reverts and edits that were reverted.
 */
class CollaboratorLookup {
	private IConnectionProvider $dbProvider;
	private NamespaceInfo $namespaceInfo;
	private GroupPermissionsLookup $groupPermissionsLookup;
	private TempUserConfig $tempUserConfig;
	private ChangeTagsStore $changeTagsStore;

	public function __construct(
		IConnectionProvider $dbProvider,
		NamespaceInfo $namespaceInfo,
		GroupPermissionsLookup $groupPermissionsLookup,
		TempUserConfig $tempUserConfig,
		ChangeTagsStore $changeTagsStore
	) {
		$this->dbProvider = $dbProvider;
		$this->namespaceInfo = $namespaceInfo;
		$this->groupPermissionsLookup = $groupPermissionsLookup;
		$this->tempUserConfig = $tempUserConfig;
		$this->changeTagsStore = $changeTagsStore;
	}

	/**
	 * @param int $actorId Actor of the creator
	 * @return string[][] For each page the user created, the timestamps (TS_MW) of the first
	 *  counted edit of each other user, oldest first
	 */
	public function getCollaborations( int $actorId ): array {
		if ( $actorId === 0 ) {
			return [];
		}
		$dbr = $this->dbProvider->getReplicaDatabase();
		$query = $dbr->newSelectQueryBuilder()
			->select( [ 'page' => 'other.rev_page', 'first' => 'MIN(other.rev_timestamp)' ] )
			->from( 'revision', 'created' )
			->join( 'page', null, 'page_id = created.rev_page' )
			->join( 'revision', 'other', 'other.rev_page = created.rev_page' )
			->join( 'actor', null, 'actor_id = other.rev_actor' )
			->where( [
				'created.rev_actor' => $actorId,
				'created.rev_parent_id' => 0,
				self::isNotDeleted( $dbr, 'created.rev_deleted' ),
				'page_namespace' => $this->namespaceInfo->getContentNamespaces(),
				'page_is_redirect' => 0,
				$dbr->expr( 'other.rev_actor', '!=', $actorId ),
				$dbr->expr( 'actor_user', '!=', null ),
				self::isNotDeleted( $dbr, 'other.rev_deleted' ),
			] )
			->groupBy( [ 'other.rev_page', 'other.rev_actor' ] )
			->caller( __METHOD__ );

		if ( $this->tempUserConfig->isKnown() ) {
			$query->andWhere(
				$this->tempUserConfig->getMatchCondition( $dbr, 'actor_name', IExpression::NOT_LIKE )
			);
		}

		$botGroups = $this->groupPermissionsLookup->getGroupsWithPermission( 'bot' );
		if ( $botGroups ) {
			$query->leftJoin( 'user_groups', null, [
				'ug_user = actor_user',
				'ug_group' => $botGroups,
				$dbr->expr( 'ug_expiry', '=', null )->or( 'ug_expiry', '>', $dbr->timestamp() ),
			] )
				->andWhere( [ 'ug_user' => null ] );
		}

		$tagIds = $this->changeTagsStore->getTagIdsFromNames(
			array_merge( [ ChangeTags::TAG_REVERTED ], ChangeTags::REVERT_TAGS )
		);
		if ( $tagIds ) {
			$query->leftJoin( 'change_tag', null, [
				'ct_rev_id = other.rev_id',
				'ct_tag_id' => array_values( $tagIds ),
			] )
				->andWhere( [ 'ct_id' => null ] );
		}

		$collaborations = [];
		foreach ( $query->fetchResultSet() as $row ) {
			$collaborations[(int)$row->page][] = wfTimestamp( TS_MW, $row->first );
		}
		foreach ( $collaborations as &$timestamps ) {
			sort( $timestamps );
		}
		return $collaborations;
	}

	/**
	 * @param string[][] $collaborations Return value of getCollaborations()
	 * @return int The largest number of other users who edited one page
	 */
	public static function getMaxCollaborators( array $collaborations ): int {
		return $collaborations ? max( array_map( 'count', $collaborations ) ) : 0;
	}

	/**
	 * @param string[][] $collaborations Return value of getCollaborations()
	 * @param int $n
	 * @return string|null When a page first had n other users, or null if none has
	 */
	public static function getNthCollaboratorTimestamp( array $collaborations, int $n ): ?string {
		$timestamps = [];
		foreach ( $collaborations as $pageTimestamps ) {
			if ( isset( $pageTimestamps[$n - 1] ) ) {
				$timestamps[] = $pageTimestamps[$n - 1];
			}
		}
		return $timestamps ? min( $timestamps ) : null;
	}

	private static function isNotDeleted( IReadableDatabase $dbr, string $field ): string {
		return $dbr->bitAnd( $field, RevisionRecord::DELETED_USER ) . ' = 0';
	}
}
