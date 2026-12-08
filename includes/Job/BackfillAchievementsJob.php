<?php

namespace MediaWiki\Extension\AchievementBadges\Job;

use MediaWiki\Extension\AchievementBadges\AchievementBackfiller;
use MediaWiki\JobQueue\GenericParameterJob;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\MediaWikiServices;

/**
 * Gives an achievement to the users who earned it before it existed. Queued by ApiBackfillAchievements.
 */
class BackfillAchievementsJob extends Job implements GenericParameterJob {
	public const TYPE = 'achievementBadgesBackfill';

	/**
	 * @param array $params With 'key', the achievement to give, and 'notify', whether to
	 *  notify the users
	 */
	public function __construct( array $params ) {
		parent::__construct( self::TYPE, $params );
		$this->removeDuplicates = true;
	}

	public static function newSpec( string $key, bool $notify ): JobSpecification {
		return new JobSpecification(
			self::TYPE,
			[ 'key' => $key, 'notify' => $notify ],
			[ 'removeDuplicates' => true ]
		);
	}

	/** @inheritDoc */
	public function run() {
		/** @var AchievementBackfiller $backfiller */
		$backfiller = MediaWikiServices::getInstance()->getService( 'AchievementBadgesAchievementBackfiller' );
		$backfiller->backfill( [ $this->params['key'] ], false, $this->params['notify'] ?? false );
		return true;
	}
}
