<?php

namespace MediaWiki\Extension\AchievementBadges\Special;

use Language;
use MediaWiki\Extension\AchievementBadges\Achievement;
use MediaWiki\Extension\AchievementBadges\Constants;
use MediaWiki\Extension\BetaFeatures\BetaFeatures;
use MediaWiki\Html\TemplateParser;
use MediaWiki\Languages\LanguageFactory;
use MediaWiki\Linker\Linker;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserOptionsLookup;
use MediaWiki\Utils\UrlUtils;
use Message;
use NamespaceInfo;
use Psr\Log\LoggerInterface;
use SpecialPage;
use User;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Special page
 *
 * @file
 */

class SpecialShareAchievement extends SpecialPage {

	public const PAGE_NAME = 'ShareAchievement';

	private TemplateParser $templateParser;
	private LoggerInterface $logger;
	private string $base64subPage;
	private User $obtainer;
	private Language $obtainerLang;
	private User $viewer;
	private string $suffixedKey;
	private string $unsuffixedKey;
	private string $achievementType;
	private array $registry;
	private Message $achvNameMsg;
	private LanguageFactory $languageFactory;
	private IConnectionProvider $dbProvider;
	private UrlUtils $urlUtils;
	private UserFactory $userFactory;
	private UserOptionsLookup $userOptionsLookup;

	public function __construct(
		LanguageFactory $languageFactory,
		IConnectionProvider $dbProvider,
		UrlUtils $urlUtils,
		UserFactory $userFactory,
		UserOptionsLookup $userOptionsLookup
	) {
		parent::__construct( self::PAGE_NAME );
		$this->languageFactory = $languageFactory;
		$this->dbProvider = $dbProvider;
		$this->urlUtils = $urlUtils;
		$this->userFactory = $userFactory;
		$this->userOptionsLookup = $userOptionsLookup;
		$this->templateParser = new TemplateParser( __DIR__ . '/../templates' );
		$this->logger = LoggerFactory::getInstance( 'AchievementBadges' );
	}

	/**
	 * @inheritDoc
	 */
	public function execute( $subPage ) {
		$this->addHelpLink( 'Extension:AchievementBadges' );

		$viewer = $this->viewer = $this->getUser();
		$out = $this->getOutput();
		$out->addModuleStyles( 'ext.achievementbadges.special.shareachievement.styles' );
		$config = $this->getConfig();

		$split = explode( '/', base64_decode( $subPage ?? '' ) ?: '', 2 );
		if ( count( $split ) !== 2 ) {
			$out->addWikiTextAsInterface( $this->msg( 'special-shareachievement-invalid' )->parse() );
			return;
		}
		$this->base64subPage = $subPage;

		[ $obtainerId, $key ] = $split;
		$this->obtainer = $this->userFactory->newFromId( (int)$obtainerId );
		if ( !$this->obtainer ) {
			$out->addWikiTextAsInterface( $this->msg( 'special-shareachievement-invalid-username' )->parse() );
			return;
		}
		[ $this->suffixedKey, $this->unsuffixedKey, ] = Achievement::extractKeySegments( $key );
		$this->achievementType = $this->suffixedKey === $this->unsuffixedKey ? 'instant' : 'stats';
		$this->registry = $config->get( Constants::CONFIG_KEY_ACHIEVEMENTS );
		if ( !array_key_exists( $this->unsuffixedKey, $this->registry ) ) {
			$out->addWikiTextAsInterface( $this->msg( 'special-shareachievement-invalid-achievement-name' )
				->parse() );
			return;
		}

		$obtainerLang = $this->languageFactory->getLanguage(
			$this->userOptionsLookup->getOption( $this->obtainer, 'language' )
		);
		$this->obtainerLang = $obtainerLang;
		$this->achvNameMsg = $this->msg( 'achievementbadges-achievement-name-' . ( $this->suffixedKey ),
			$this->obtainer->getName() );
		$achvName = $this->achvNameMsg->text();

		$pageHeader = $this->msg( 'special-shareachievement-title', $this->obtainer->getName(), $achvName )
			->parse();
		$out->setHTMLTitle( $this->msg( 'pagetitle' )->plaintextParams( $pageHeader )->text() );
		if ( !$viewer->isAnon() ) {
			$out->setSubTitle( '< ' . Linker::link( SpecialPage::getTitleFor( SpecialAchievements::PAGE_NAME ),
				$this->msg( 'special-achievements' )->escaped() ) );
		}

		$data = $this->getBadgeData();
		if ( !$data ) {
			$out->addWikiTextAsInterface( $this->msg( 'special-shareachievement-invalid' )->parse() );
			return;
		}

		$data['text-share-header'] = $this->msg( 'special-shareachievement-header-share',
			$this->obtainer->getName() );
		$data['data-share'] = $this->getSnsShareData();

		$betaConfigEnabled = $config->get( Constants::CONFIG_KEY_ENABLE_BETA_FEATURE );
		$userBetaEnabled = $betaConfigEnabled && BetaFeatures::isFeatureEnabled( $viewer,
				Constants::PREF_KEY_ACHIEVEMENT_ENABLE );
		if ( $viewer->isAnon() ) {
			$data['text-suggestion'] = $this->msg( 'special-shareachievement-suggestion-sign-up' )->parse();
		} elseif ( $betaConfigEnabled && !$userBetaEnabled ) {
			$data['text-suggestion'] = $this->msg( 'special-shareachievement-suggestion-beta',
				$viewer->getName() )->parse();
		}

		$this->getOutput()->addHTML( $this->templateParser->processTemplate( 'SpecialShareAchievement', $data ) );
		$this->addMeta();
	}

	/**
	 * @return array|bool
	 */
	private function getBadgeData() {
		$config = $this->getConfig();
		$out = $this->getOutput();

		$registry = $this->registry[$this->unsuffixedKey];
		if ( $registry['type'] !== $this->achievementType ) {
			return false;
		}
		$dbr = $this->dbProvider->getReplicaDatabase();
		$query = Achievement::getQueryInfo( $dbr );
		$query['conds'] = array_merge( $query['conds'], [
			'log_action' => $this->unsuffixedKey,
			'log_actor' => $this->obtainer->getActorId(),
		] );
		unset( $query['fields'] );
		$row = $dbr->newSelectQueryBuilder()
			->select( 'log_timestamp' )
			->queryInfo( $query )
			->caller( __METHOD__ )
			->fetchRow();
		if ( !$row ) {
			return false;
		}
		[ , , $index ] = Achievement::extractKeySegments( $this->suffixedKey );
		$iconPath = Achievement::getAchievementIcon( $this->getConfig(), $this->obtainerLang,
			Achievement::getIconPath( $registry, $index ) );
		$achvName = $this->achvNameMsg->text();
		$obtainerText = $this->obtainer->getName();
		$description = $this->msg( 'achievementbadges-achievement-description-' . $this->suffixedKey )
			->plaintextParams( $obtainerText );
		$topMessage = $this->obtainer->equals( $this->viewer ) ? $this->msg( 'special-shareachievement-message' )
			: $this->msg( 'special-shareachievement-message-other' );
		$topMessage->params( $obtainerText );

		return [
			'text-message' => $topMessage->parse(),
			'text-name' => $achvName,
			'text-description' => $description,
			'text-obtainer' => $obtainerText,
			'text-icon' => $iconPath,
		];
	}

	/** @return array */
	private function getSnsShareData() {
		$config = $this->getConfig();
		$obtainer = $this->obtainer;

		$titleUrl = $this->getUrlForShare();
		$tweet = $obtainer->equals( $this->viewer )
			? 'special-shareachievement-tweet'
			: 'special-shareachievement-tweet-viewer';

		// MediaWiki 1.47 added share() to mediawiki.page.ready, which opens the
		// browser's share sheet. It reaches any app the reader has, so it replaces
		// the per-service links.
		if ( version_compare( MW_VERSION, '1.47', '>=' ) ) {
			$this->getOutput()->addModules( 'ext.achievementbadges.special.shareachievement' );
			$text = $this->msg( $tweet )
				->plaintextParams( $obtainer->getName() )
				->plaintextParams( $this->achvNameMsg->text() )
				->plaintextParams( '' )
				->text();
			return [ [
				'text-id' => 'share-achievement-share',
				'text-text' => $this->msg( 'special-shareachievement-item-share' ),
				'text-url' => $titleUrl,
				'text-share-text' => trim( $text ),
				'bool-primary' => true,
			] ];
		}

		$share = [];
		$facebookAppId = $config->get( Constants::CONFIG_KEY_FACEBOOK_APP_ID );
		if ( $facebookAppId ) {
			$url = 'https://www.facebook.com/dialog/share?' .
				"app_id=$facebookAppId" .
				'&display=popup' .
				'&href=' . urlencode( $titleUrl );
			$share[] = [
				'text-id' => 'share-achievement-facebook',
				'bool-new-window' => true,
				'text-text' => $this->msg( 'special-shareachievement-item-facebook' ),
				'text-url' => $url,
			];
		}
		$tweet = $this->msg( $tweet );
		$tweet = $tweet->plaintextParams( $obtainer->getName() )
			->plaintextParams( $this->achvNameMsg->text() )
			->plaintextParams( $titleUrl )
			->parse();
		$tweetUrl = 'https://twitter.com/intent/tweet?text=' . urlencode( $tweet );
		$share[] = [
			'text-id' => 'share-achievement-twitter',
				'bool-new-window' => true,
			'text-text' => $this->msg( 'special-shareachievement-item-twitter' ),
			'text-url' => $tweetUrl,
		];

		return $share;
	}

	/**
	 * Returns english url to avoid very long url which is built by urlencode() with other languages than english.
	 * @return string
	 */
	private function getUrlForShare() {
		$titleText = NamespaceInfo::CANONICAL_NAMES[NS_SPECIAL] . ':' . self::PAGE_NAME . '/' . $this->base64subPage;
		$articlePath = $this->getConfig()->get( MainConfigNames::ArticlePath );
		$localUrl = str_replace( '$1', $titleText, $articlePath );
		return $this->urlUtils->expand( $localUrl ) ?? '';
	}

	private function addMeta() {
		$sitename = $this->getConfig()->get( MainConfigNames::Sitename );
		$obtainerLang = $this->obtainerLang;
		$achvNameMsg = $this->msg( 'achievementbadges-achievement-name-' . ( $this->suffixedKey ),
			$this->obtainer->getName() );
		$achvName = $achvNameMsg->inLanguage( $obtainerLang )->text();
		$registry = $this->registry;
		$ogImagePath = $registry['og-image'] ?? $registry['icon'] ?? null;
		$ogImagePath = Achievement::getAchievementOgImage( $this->getConfig(), $obtainerLang, $ogImagePath );

		$meta = [];

		$meta['title'] = $this->msg( 'special-shareachievement-title',
			$this->obtainer->getName(), $achvName )->inLanguage( $obtainerLang )->text();
		$meta['og:type'] = 'article';
		$meta['og:site_name'] = $sitename;
		$meta['og:title'] = $meta['title'];
		$meta['og:description'] =
			$this->msg( 'special-shareachievement-external-description' )
				->plaintextParams( $this->obtainer->getName() )
				->plaintextParams( $achvName )
				->inLanguage( $obtainerLang )->text();
		$meta['description'] = $meta['og:description'];
		$ogImage = $this->urlUtils->expand( $ogImagePath );
		if ( $ogImage !== null ) {
			$meta['og:image'] = $ogImage;
		}

		$out = $this->getOutput();
		foreach ( $meta as $property => $value ) {
			$out->addMeta( $property, $value );
		}
	}

	/**
	 * @inheritDoc
	 */
	public function getDescription() {
		return $this->msg( 'special-shareachievement' );
	}

	/**
	 * @inheritDoc
	 */
	protected function getGroupName() {
		return 'users';
	}
}
