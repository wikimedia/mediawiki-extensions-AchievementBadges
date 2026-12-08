<?php
namespace MediaWiki\Extension\AchievementBadges;

use MediaWiki\Extension\AchievementBadges\Hooks\HookRunner;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;

return [
	'AchievementBadgesAchievementBackfiller' => static function (
		MediaWikiServices $services
	): AchievementBackfiller {
		return new AchievementBackfiller(
			$services->getMainConfig(),
			$services->getConnectionProvider(),
			$services->getService( 'AchievementBadgesAchievementManager' ),
			$services->getUserNameUtils(),
			$services->getObjectFactory()
		);
	},
	'AchievementBadgesAchievementManager' => static function (
		MediaWikiServices $services
	): AchievementManager {
		return new AchievementManager(
			$services->getMainConfig(),
			$services->getConnectionProvider(),
			$services->getUserFactory(),
			$services->getNotificationService(),
			LoggerFactory::getInstance( 'AchievementBadges' )
		);
	},
	'AchievementBadgesAchievementStatistics' => static function (
		MediaWikiServices $services
	): AchievementStatistics {
		return new AchievementStatistics(
			$services->getMainConfig(),
			$services->getConnectionProvider(),
			$services->getMainWANObjectCache()
		);
	},
	'AchievementBadgesCollaboratorLookup' => static function (
		MediaWikiServices $services
	): CollaboratorLookup {
		return new CollaboratorLookup(
			$services->getConnectionProvider(),
			$services->getNamespaceInfo(),
			$services->getGroupPermissionsLookup(),
			$services->getTempUserConfig(),
			$services->getChangeTagsStore()
		);
	},
	'AchievementBadgesHookRunner' => static function ( MediaWikiServices $services ): HookRunner {
		return new HookRunner( $services->getHookContainer() );
	},
];
