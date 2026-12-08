<?php

namespace MediaWiki\Extension\AchievementBadges\Backfill;

/**
 * Finds from past records who earned an achievement and when, so that the achievement can
 * be given to the users who earned it before it existed. An achievement gives an
 * ObjectFactory spec of its finder in the 'backfill' entry of its definition.
 */
interface AchievementFinder {
	/**
	 * @param array $achievement Definition of the achievement
	 * @return array[] For an instant achievement, [ user id, user name, timestamp ] for each
	 *  user who earned it. For a stats achievement, [ user id, user name, value, timestamp
	 *  getter ] for each user who has a value, where the getter takes a threshold and
	 *  returns when the user reached it, or null if that is not known.
	 */
	public function find( array $achievement ): array;
}
