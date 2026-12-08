<?php

namespace MediaWiki\Extension\AchievementBadges\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Extension\AchievementBadges\AchievementBackfiller;
use MediaWiki\Extension\AchievementBadges\Job\BackfillAchievementsJob;
use MediaWiki\JobQueue\JobQueueGroup;
use Wikimedia\ParamValidator\ParamValidator;

/**
 * Gives an achievement to the users who earned it before it existed, found from past
 * records, without notifications unless asked for. With dryrun, counts the users who would get each level
 * instead.
 */
class ApiBackfillAchievements extends ApiBase {
	private AchievementBackfiller $backfiller;
	private JobQueueGroup $jobQueueGroup;

	public function __construct(
		ApiMain $main,
		string $moduleName,
		AchievementBackfiller $backfiller,
		JobQueueGroup $jobQueueGroup
	) {
		parent::__construct( $main, $moduleName );
		$this->backfiller = $backfiller;
		$this->jobQueueGroup = $jobQueueGroup;
	}

	/** @inheritDoc */
	public function execute() {
		$this->checkUserRightsAny( 'achievementbadges-backfill' );
		$params = $this->extractRequestParams();
		$key = $params['key'];
		$result = [ 'key' => $key ];
		if ( $params['dryrun'] ) {
			$levels = $this->backfiller->backfill( [ $key ], true )[$key] ?? [];
			ksort( $levels );
			$result['dryrun'] = true;
			$result['levels'] = [];
			foreach ( $levels as $level => $count ) {
				$result['levels'][] = [ 'level' => $level, 'count' => $count ];
			}
			$result['total'] = array_sum( $levels );
		} else {
			$this->jobQueueGroup->push( BackfillAchievementsJob::newSpec( $key, $params['notify'] ) );
			$result['queued'] = true;
		}
		$this->getResult()->addValue( null, $this->getModuleName(), $result );
	}

	/** @inheritDoc */
	public function mustBePosted() {
		return true;
	}

	/** @inheritDoc */
	public function isWriteMode() {
		return true;
	}

	/** @inheritDoc */
	public function needsToken() {
		return 'csrf';
	}

	/** @inheritDoc */
	public function getAllowedParams() {
		return [
			'key' => [
				ParamValidator::PARAM_TYPE => $this->backfiller->getBackfillableKeys(),
				ParamValidator::PARAM_REQUIRED => true,
			],
			'notify' => [
				ParamValidator::PARAM_TYPE => 'boolean',
				ParamValidator::PARAM_DEFAULT => false,
			],
			'dryrun' => [
				ParamValidator::PARAM_TYPE => 'boolean',
				ParamValidator::PARAM_DEFAULT => false,
			],
		];
	}

	/** @inheritDoc */
	protected function getExamplesMessages() {
		return [
			'action=backfillachievements&key=collaborated-page&dryrun=1&token=123ABC'
				=> 'apihelp-backfillachievements-example-dryrun',
			'action=backfillachievements&key=collaborated-page&token=123ABC'
				=> 'apihelp-backfillachievements-example-run',
		];
	}
}
