# Changelog

Versions and bullets are arranged chronologically from latest to oldest.

## Unreleased

- Localisations update.
- Remove AddThis.
- Stop loading the Facebook JavaScript SDK on Special:ShareAchievement. The Facebook share link still works as a plain link.
- Each built-in achievement has its own icon now, and the fallback icon is redrawn in the same style. `$wgAchievementBadgesAchievementFallbackIcon` is used only for achievements without an icon.
- New achievement for watching a page from the watch star or other API calls. Pages watched while editing do not count.
- New achievement for turning on the dark mode of the DarkMode extension. It is available only when DarkMode is installed.
- New achievement for uploading a file. It is available only when `$wgEnableUploads` is on.
- New achievement for coming back after more than six months without editing. A registered user gets it on the first page view of a day, before editing again.
- New achievement for moving a page.
- New achievement for turning on a gadget of the Gadgets extension. It is available only when Gadgets is installed.
- Each level of the edit count, edit size and page creation achievements has its own icon. An achievement of the `stats` type can set the new `icons` property, a list of icons for each threshold.

## v0.3.1

- (internal) Replaced the use of the deprecated `User::getOption()`.

## v0.3.0

Breaking changes:

- The default value of `$wgAchievementBadgesReplaceEchoThankYouEdit` is `false` now.
- The sign-in achievement is now disabled by default. Set `$wgAchievementBadgesReplaceEchoWelcome` to `true` to enable it.

## v0.2.2

Note: this version requires MediaWiki 1.36+. earlier versions are no longer supported.
If you still use those versions of MediaWiki, please use REL1_35 branch instead of this release.

ENHANCEMENTS:

- Localisations update.

## v0.2.1

- Add a new configuration variable `$wgAchievementBadgesAddThisId` for pubid and tool id of [AddThis](https://www.addthis.com/). If it is set, `$wgAchievementBadgesFacebookAppId` will be ignored.

  ```php
  // Basic usage
  $wgAchievementBadgesAddThisId = 'xx-xxxxxxxxxxxxxxxx';

  // If you have multiple tools, you must specify the tool id.
  $wgAchievementBadgesAddThisId = [
    'pub' => 'xx-xxxxxxxxxxxxxxxx',
    'tool' => 'xxxx',
  ];
  ```

## v0.2.0

### Breaking changes

- Special:ShareAchievementBadge is renamed to Special:ShareAchievement
- The prefix of the achievement system messages changed.
  `achievement-name-foo` &rarr; `achievementbadges-achievement-name-foo`
  `achievement-hint-foo` &rarr; `achievementbadges-achievement-hint-foo`
  `achievement-description-foo` &rarr; `achievementbadges-achievement-description-foo`

### Enhancements

- Special:ShareAchievement
  - Use English title always to avoid very long url which is built by `urlencode()`
  - Change the message of tweet when the user who sends the tweet is not the obtainer.
  - Add `<meta name="title">`
- `Special:Achievements/<OTHER_USERNAME>` will show the list of the other user's achieved achievements.
- Add a contributions tool link that links to Special:Achievements.

### Others

- Do not require Extension:Echo. it is just an option now.

## v0.1.1

- Fix bad url on sharing to Facebook

## v0.1.0

### Breaking changes

- Relicense under AGPL-3.0
- $wgAchievementBadgesAchievementFallbackIcon - This setting is now relative to $wgScriptPath.

### New configuration

- $wgAchievementBadgesAchievementFallbackOpenGraphImage - This is the path to the fallback image that displays as an Open Graph image Special:ShareAchievementBadge. This is relative to $wgScriptPath and its MIME type should be one of image/jpeg, image/gif or image/png.
- $wgAchievementBadgesFacebookAppId - If defined, a link to share to Facebook appears in Special:ShareAchievementBadge

### Enhancements

- Special:ShareAchievementBadge
  - Show additional message to disabled users and anon users
  - Add share buttons.
  - Provide `<meta name="description">` and `<meta property="og:image">`.
  - Add link for Special:Achievements.
  - Encode the subpage with base64
- Add new achievements: thanks and be-thanked
- Add links to notifications.
- Bundle achievement notifications.

### Developer changes

- Add Achievement::getQueryInfo().

#### Achievement registering changes

- New properties:
  - `og-image` - An image URL which should represent the achievement within the graph. This is relative to $wgScriptPath. If it is not specified and `icon` property is present, `icon` is used for this.

### Other changes

- Run Phan.
- Run prettier on YAML.

## v0.0.2

### New configuration

- $wgAchievementBadgesAchievementFallbackIcon - This is the path to the fallback icons that displays in Special:Achievements.
- $wgAchievementBadgesReplaceEchoThankYouEdit - When this is set to true, the edit milestone notifications offered by Echo will be not sent.
- $wgAchievementBadgesDisabledAchievements - This is a list contains keys of achievements that should be unregistered. Wiki administrators can use this to disable a built-in achievement.

### Enhancements

- Add new achievements:
  - contribs-{sun,mon,tues,wednes,thurs,fri,satur}day
  - create-page
  - edit-page
  - edit-size
  - enable-achievement-badges
  - long-user-page
  - sign-up
  - visual-edit
- Changes in Special:Achievements:
  - Add icon, body text and timestamp to each achievement.
  - Add an animation.
- Log achievements to Special:Log and show on Special:Achievements.
- Add a icon to BetaFeatures preference and Echo notifications.
- Link to the achievement fragment from notification.
- Add experimental Special:ShareAchievementBadge.

### Bug Fixes

- Do not allow system users to achieve achievements.
- Suppress Echo's welcome notification when it is replaced with the sign-up achievement.
- Fix duplicated items on Special:Achievements
- Do not allow user who disables AB to earn achievement

### Developer changes

- Hook calling uses new HookContainer.
- Add SpecialAchievementsBeforeGetEarned Hook.

#### Achievement registering changes

- New properties:
  - `type` - There is now two type: `'instant'` and `'stats'`. Read [extension.json](/extension.json) for details.
  - `priority` - This is used to ordering on Special:Achievements. (default: 1000)

### Other changes

- Introduce Quibble tests.
- Store loggers in classes as a member variable.
- Use LocalUserCreatedHook instead of AddNewAccountHook
- Use a configuration variable and the ExtensionFunction to register achievements.

## v0.0.1

- Run prettier on Markdown.
- Provide basic process for registering and firing a achievement.
- Make the extension could be provided as a beta feature.
- Add a bare special page Special:Achievements.
- Add a Github actions workflow to lint PHP, JSON and LESS.
