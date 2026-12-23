<?php /** The "General" tab. For the variables and the $field function see list.php. */ ?>
<fieldset>
<legend><?= e(t('Website')) ?></legend>
<?php
$field('site_name', 'Site name', 'text', '', 'maxlength="150" required');
if (Talea\Core\SiteUrl::locked($app->db())) {
    // the server sets the address (TALEA_SITE_URL, applied when the site starts): shown, not saved
    $field('site_url', 'Site address', 'url', 'Set by the server (TALEA_SITE_URL). It is applied when the site starts: change it in the hosting and restart the site.', 'readonly');
} else {
    $field('site_url', 'Site address', 'url', 'For example https://www.example.com, without a trailing slash. Links in e-mails, RSS, the sitemap and notifications are built from it. Change it after moving to another domain.', 'required placeholder="https://"');
}
if (in_array('site_url', $invalidFields, true) && !Talea\Core\SiteUrl::locked($app->db())) {
    echo '<div class="row"><span class="caption"></span><div><label><input type="checkbox" name="site_url_confirm" value="1"> ', e(t('Change the host name anyway')), '</label></div></div>';
}
$field('site_description', 'Site description', 'lines', 'One or two sentences – a motto, a description for search engines and RSS.');
$field('site_email', 'Site email', 'email', 'System notifications are sent to it.');
?>
<div class="row">
	<label for="require_2fa"><?= e(t('Two-factor sign-in')) ?></label>
	<div><select id="require_2fa" name="require_2fa">
<?php foreach (['' => 'optional', 'admins' => 'required for administrators', 'everyone' => 'required for all users'] as $k => $n): ?>
		<option value="<?= e($k) ?>"<?= ($values['require_2fa'] ?? '') === $k ? ' selected' : '' ?>><?= e(t($n)) ?></option>
<?php endforeach ?>
	</select><span class="help"><?= e(t('Anyone who must have it and has not turned it on yet can only reach My account after signing in until they set it up.')) ?></span></div>
</div>
<?php $field('passkey_only', 'Passkey-only sign-in', 'flag', 'Every account that has a passkey for this site signs in only with it, or with the password and a backup code. It applies to an account only once it has a passkey for this site, so nobody is locked out.'); ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'weaken-confirm', 'watch' => ['site_url', 'redirect_to_site_url', 'require_2fa', 'passkey_only'], 'title' => t('Confirm these settings'), 'text' => t('These settings decide what runs on your site, where data and mail go, where the backups are kept or how people sign in. Confirm with your current password to save them.')]) ?>
<?php $autoSuspend = explode(',', $values['auto_suspend'] ?? ''); ?>
<div class="row">
	<span class="caption"><?= e(t('Suspend automatically')) ?></span>
	<div class="options">
		<label><input type="checkbox" name="auto_suspend[]" value="<?= e(Talea\Core\SecurityHygiene::SUSPEND_ACCOUNTS) ?>"<?= in_array(Talea\Core\SecurityHygiene::SUSPEND_ACCOUNTS, $autoSuspend, true) ? ' checked' : '' ?>> <?= e(t('block accounts nobody has used for %d days (never the last administrator)', Talea\Core\SecurityHygiene::ACCOUNT_DAYS)) ?></label><br>
		<label><input type="checkbox" name="auto_suspend[]" value="<?= e(Talea\Core\SecurityHygiene::SUSPEND_CONNECTIONS) ?>"<?= in_array(Talea\Core\SecurityHygiene::SUSPEND_CONNECTIONS, $autoSuspend, true) ? ' checked' : '' ?>> <?= e(t('revoke Claude connections nobody has used for %d days', Talea\Core\SecurityHygiene::CONNECTION_DAYS)) ?></label>
		<span class="help"><?= e(t('Checked once a day. While this is off, System status and the site audit only report unused accounts and connections. A blocked account shows the reason in Users and an administrator can reactivate it; a revoked connection has to be connected again.')) ?></span>
	</div>
</div>
<?php
?>
<?php if (($additionalLanguages = Talea\Core\Language::additional($app->settings())) !== []): ?>
<details class="advanced"<?= array_filter($additionalLanguages, fn (string $j): bool => ($values['site_name_' . $j] ?? '') . ($values['site_description_' . $j] ?? '') !== '') !== [] ? ' open' : '' ?>>
<summary><?= e(t('Name and description in other language versions')) ?></summary>
<p class="help"><?= e(t('An empty field means the same text as in the default language.')) ?></p>
<?php foreach ($additionalLanguages as $j): ?>
<div class="row"><label for="site_name_<?= e($j) ?>"><?= e(t('Site name')) ?> (<?= e(strtoupper($j)) ?>)</label><div><input class="textfield wide" type="text" id="site_name_<?= e($j) ?>" name="site_name_<?= e($j) ?>" value="<?= e($values['site_name_' . $j] ?? '') ?>" maxlength="150" lang="<?= e(Talea\Core\Language::tag($j)) ?>"></div></div>
<div class="row"><label for="site_description_<?= e($j) ?>"><?= e(t('Site description')) ?> (<?= e(strtoupper($j)) ?>)</label><div><textarea class="textbox row" id="site_description_<?= e($j) ?>" name="site_description_<?= e($j) ?>" rows="2" cols="60" lang="<?= e(Talea\Core\Language::tag($j)) ?>"><?= e($values['site_description_' . $j] ?? '') ?></textarea></div></div>
<?php endforeach ?>
</details>
<?php endif ?>
<div class="row">
	<label for="time_zone"><?= e(t('Time zone')) ?></label>
	<div><select id="time_zone" name="time_zone">
<?php foreach (DateTimeZone::listIdentifiers() as $timeZone): ?>
		<option value="<?= e($timeZone) ?>"<?= $values['time_zone'] === $timeZone ? ' selected' : '' ?>><?= e(str_replace('_', ' ', $timeZone)) ?></option>
<?php endforeach ?>
	</select>
	<span class="help"><?= e(t('Scheduled news is published and dates are shown according to it. It is now %s.', format_date(new DateTimeImmutable(), true))) ?> <?= e(t('Changing it does not convert dates already saved: they keep their clock time.')) ?></span></div>
</div>
<div class="row">
	<label for="trusted_proxy"><?= e(t('The site runs behind')) ?></label>
	<div><select id="trusted_proxy" name="trusted_proxy">
		<option value=""<?= ($values['trusted_proxy'] ?? '') === '' ? ' selected' : '' ?>><?= e(t('nothing else – visitors connect directly or through my own proxy')) ?></option>
		<option value="cloudflare"<?= ($values['trusted_proxy'] ?? '') === 'cloudflare' ? ' selected' : '' ?>>Cloudflare</option>
	</select>
	<span class="help"><?= e(t('Your address as the site sees it: %s.', Talea\Core\Antispam::visitorIp($app->request->serverValues(), $values['trusted_proxy'] ?? ''))) ?> <?= e(t('The sign-in, password reset and Claude connection limits and the limits of the public site (forms, newsletter, bookings, search) count visitors by it; behind Cloudflare choose Cloudflare. A reverse proxy in front of the container is set with the TALEA_TRUSTED_PROXIES environment variable (see docs/DEPLOYMENT.md), otherwise all visitors look alike.')) ?></span></div>
</div>
<div class="row">
	<label for="site_language"><?= e(t('Site language')) ?></label>
	<div><select id="site_language" name="site_language">
<?php foreach (Talea\Core\Language::AVAILABLE as $code => [$languageName]): ?>
		<option value="<?= e($code) ?>"<?= $values['site_language'] === $code ? ' selected' : '' ?>><?= e($languageName) ?></option>
<?php endforeach ?>
	</select>
	<span class="help"><?= e(t('The site texts (Search, News, Read more…) are in this language, and the site declares it to search engines.')) ?></span>
<?php if (!Talea\Core\Language::hasVisitorTexts($values['site_language'])): ?>
	<p class="notice notice-warning"><?= e(t('Texts for visitors (Search, Read more, form messages, the cookie bar…) are not translated into %s yet: the site shows them in English.', Talea\Core\Language::AVAILABLE[$values['site_language']][0] ?? $values['site_language'])) ?></p>
<?php endif ?>
	</div>
</div>
<?php if (in_array('de', array_map(Talea\Core\Language::base(...), array_merge([$values['site_language']], explode(',', $values['additional_languages']))), true)): ?>
<div class="row">
	<label for="german_register"><?= e(t('Form of address in German')) ?></label>
	<div><select id="german_register" name="german_register">
		<option value="formal"<?= $values['german_register'] === 'formal' ? ' selected' : '' ?>><?= e(t('Formal (Sie)')) ?></option>
		<option value="informal"<?= $values['german_register'] === 'informal' ? ' selected' : '' ?>><?= e(t('Informal (du)')) ?></option>
	</select>
	<span class="help"><?= e(t('How the German texts for visitors address them (forms, search, cookie bar). The administration has its own choice in My account.')) ?></span></div>
</div>
<?php endif ?>
<?php if (Talea\Core\Extensions::isEnabled($app->settings(), 'languages')): ?>
<div class="row" id="additional_languages">
	<span class="caption"><?= e(t('Other language versions')) ?></span>
	<div class="options">
		<div class="options-languages">
<?php foreach (Talea\Core\Language::AVAILABLE as $code => [$languageName]): if ($code === $values['site_language']) { continue; } ?>
		<label><input type="checkbox" name="additional_languages[]" value="<?= e($code) ?>"<?= in_array($code, explode(',', $values['additional_languages']), true) ? ' checked' : '' ?>> <?= e($languageName) ?> <small>(/<?= e($code) ?>/)</small></label>
<?php endforeach ?>
		</div>
<?php // a language visitors cannot switch to yet, and why
$waiting = array_diff(Talea\Core\Language::additional($app->settings()), Talea\Core\Language::published($app->settings(), $app->db()));
if ($waiting !== []): ?>
		<span class="help"><?= e(t('Not in the language switcher yet: %s. A language appears there once the home page has a published translation.', implode(', ', array_map(fn (string $c): string => Talea\Core\Language::AVAILABLE[$c][0], $waiting)))) ?> <a href="<?= e($app->url('admin.php?module=pages&action=translations')) ?>"><?= e(t('Translations')) ?></a></span>
<?php endif ?>
		<span class="help"><?= e(t('Each version has its own pages, categories and news. A news item\'s language is set by its category. Link translations in the editor.')) ?></span>
<?php $translated = array_map(fn (string $code): string => Talea\Core\Language::AVAILABLE[$code][0], array_values(array_filter(array_keys(Talea\Core\Language::AVAILABLE), Talea\Core\Language::hasVisitorTexts(...)))); ?>
<?php $english = array_map(fn (string $code): string => Talea\Core\Language::AVAILABLE[$code][0], array_values(array_filter(Talea\Core\Language::additional($app->settings()), fn (string $code): bool => !Talea\Core\Language::hasVisitorTexts($code)))); ?>
<?php if ($english !== []): ?>
		<p class="notice notice-warning"><?= e(t('Texts for visitors are not translated into %s yet: these versions show Search, Read more, form messages and the cookie bar in English.', implode(', ', $english))) ?></p>
<?php endif ?>
		<span class="help"><?= e(t('Texts for visitors (Search, Read more…) are translated into: %s. Other languages show them in English, with dates in their own format. You write the content of pages and news in the language of the version.', implode(', ', $translated))) ?></span>
	</div>
</div>
<?php else: ?>
<?php foreach (array_filter(explode(',', $values['additional_languages'])) as $code): ?><input type="hidden" name="additional_languages[]" value="<?= e($code) ?>"><?php endforeach ?>
<?php endif ?>
</fieldset>
<fieldset>
<legend><?= e(t('Home page and news')) ?></legend>
<div class="row">
	<label for="home_page"><?= e(t('Site home page')) ?></label>
	<div><select id="home_page" name="home_page">
		<option value="0"><?= e(t('– news list –')) ?></option>
<?php foreach ($pages as $pageId => $pageTitle): ?>
		<option value="<?= e((string) $pageId) ?>"<?= $app->db()->publicId('pages', (int) $values['home_page']) === (string) $pageId ? ' selected' : '' ?>><?= e($pageTitle) ?></option>
<?php endforeach ?>
	</select>
	<span class="help"><?= e(t('The page shown at the site address. News is always at %s.', substr($app->url('news'), strlen($app->request->basePath())))) ?></span></div>
</div>
<?php $field('news_slug', 'News URL', 'text', 'The first part of the news addresses in every language: blog gives /blog/…. Empty = the default address. Lowercase letters, digits and hyphens; not the address of a page, a collection or the system. The old addresses redirect to the new one.', 'maxlength="40" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="' . e('news') . '"'); ?>
<?php $field('news_per_page', 'News items per page', 'number', '', 'min="1" max="100"'); ?>
</fieldset>
<?php
// the card is hidden unless Core\Agency says so (docs/specs/settings-ux.md 5.5)
$agencyLevel = Talea\Core\Deployment::level() === Talea\Core\Deployment::AGENCY;
$agencyRole = !$agencyLevel && Talea\Core\Agency::roleExists($app->db());
$agencyOn = $agencyLevel || $agencyRole || ($values['agency_enabled'] ?? '') === '1';
$agencyReadOnly = !Talea\Core\Agency::editable($app->db(), $app->auth()->user());
?>
<fieldset>
<legend><?= e(t('Created and maintained by')) ?></legend>
<?php if (!$agencyLevel): ?>
<div class="row">
	<span class="caption"><?= e(t('Maintained by an agency')) ?></span>
	<div class="options"><label><input type="checkbox" name="agency_enabled" value="1"<?= $agencyOn ? ' checked' : '' ?><?= $agencyRole ? ' disabled' : '' ?>> <?= e(t('Yes')) ?></label>
	<?php if ($agencyRole): ?><span class="help"><?= e(t('On automatically because a user has the Agency role')) ?></span><?php endif ?></div>
</div>
<?php endif ?>
<?php if ($agencyOn): ?>
<p class="help"><?= e(t('The agency or freelancer who looks after the site. The sign-in screen and the foot of the admin show whom to ask for help.')) ?></p>
<?php
$ro = $agencyReadOnly ? 'readonly' : '';
$field('agency_name', 'Name', 'text', '', $ro);
$field('agency_url', 'Website', 'url', '', $ro);
$field('agency_email', 'E-mail for help', 'email', '', $ro);
$field('agency_phone', 'Phone for help', 'text', '', $ro);
$field('agency_logo', 'Logo', 'text', 'A path from Media, e.g. media/2026/10/agency.svg – click the file in Media to open it, its address starts with media/.', $ro);
?>
<?php endif ?>
</fieldset>
<p class="help"><?= e(t('Host names, maintenance mode and search engines are set in')) ?> <a href="<?= e($module->url('list', ['tab' => 'address'])) ?>"><?= e(t('Address and visibility')) ?></a>.</p>
<?php /* screen mode (2.11, Front\Screen): a kiosk address for a TV or a tablet in the reception; $screenCollections address => name, $screenUrl '' until the address exists */ ?>
<details class="advanced"<?= ($values['screen_mode'] ?? '') === '1' ? ' open' : '' ?>>
<summary><?= e(t('Screen mode')) ?><?= ($values['screen_mode'] ?? '') === '1' ? ' – ' . e(t('ON')) : '' ?></summary>
<p class="help"><?= e(t('A TV or a tablet in the reception, showroom or waiting room opens the address below and rotates slides by itself: the latest news, items of the chosen collections and today\'s opening hours. The address has a secret part, so nobody finds the screen by guessing; it is not indexed and sets no cookies.')) ?></p>
<?php
$field('screen_mode', 'Screen mode on', 'flag', '');
$field('screen_seconds', 'Seconds per slide', 'number', '', 'min="' . Talea\Front\Screen::MIN_SECONDS . '" max="' . Talea\Front\Screen::MAX_SECONDS . '"');
?>
<div class="row">
	<span class="caption"><?= e(t('Collections to show')) ?></span>
	<div class="options">
<?php if ($screenCollections === []): ?>
		<span class="help"><?= e(t('The site has no collections yet.')) ?></span>
<?php else: $chosen = explode(',', $values['screen_collections'] ?? ''); ?>
<?php foreach ($screenCollections as $slug => $collectionName): ?>
		<label><input type="checkbox" name="screen_collections[]" value="<?= e($slug) ?>"<?= in_array($slug, $chosen, true) ? ' checked' : '' ?>> <?= e($collectionName) ?></label><br>
<?php endforeach ?>
<?php endif ?>
		<span class="help"><?= e(t('A collection with a date field (events, courses) shows only the upcoming items.')) ?></span>
	</div>
</div>
<?php
$field('screen_news', 'Show the latest news', 'flag', 'Up to five, with their images.');
$field('screen_hours', 'Show today\'s opening hours', 'flag', 'From Business details, with the exceptions: “Open now, until 17:00”.');
$field('screen_clock', 'Show a clock', 'flag', '');
?>
<?php if ($screenUrl !== ''): ?>
<div class="row">
	<span class="caption"><?= e(t('Screen address')) ?></span>
	<div><code id="screen-url"><?= e($screenUrl) ?></code> <button class="navigation" type="button" data-copy="#screen-url"><?= e(t('Copy address')) ?></button>
	<span class="help"><?= e(t('Open it on the screen in full-screen (kiosk) mode. Anyone with the address sees the screen – do not publish it.')) ?></span></div>
</div>
<p><button class="navigation" type="submit" name="new_screen_token" value="1"><?= e(t('Create a new address (the old one stops working)')) ?></button></p>
<?php else: ?>
<p class="help"><?= e(t('Save the settings with the screen mode on – the address is created then.')) ?></p>
<?php endif ?>
</details>
<details class="advanced">
<summary><?= e(t('Follow us')) ?></summary>
<?php foreach (Talea\Admin\Modules\Settings::SOCIAL_NETWORKS as $key => $name) { $field($key, $name, 'url', '', 'placeholder="https://"'); } ?>
<p class="help"><?= e(t('Filled-in profiles are shown in the site footer and passed to search engines.')) ?></p>
</details>
<details class="advanced">
<summary><?= e(t('More options')) ?></summary>
<?php
$field('footer_text', 'Footer text', 'text', 'For example the registered company name and company ID.', 'maxlength="300"');
$field('share_buttons', 'Share links below the news item', 'flag', 'Facebook, X, LinkedIn, WhatsApp, e-mail and copy link – no third-party scripts.');
?>
<?php $socialNetworks = Talea\Core\SocialDrafts::chosen($values['social_networks'] ?? ''); ?>
<div class="row">
	<span class="caption"><?= e(t('Social post drafts')) ?></span>
	<div class="options">
<?php foreach (Talea\Core\SocialDrafts::NETWORKS as $networkKey => $networkName): ?>
		<label><input type="checkbox" name="social_networks[]" value="<?= e($networkKey) ?>"<?= in_array($networkKey, $socialNetworks, true) ? ' checked' : '' ?>> <?= e($networkName) ?></label>
<?php endforeach ?>
		<span class="help"><?= e(t('When a news item is published, a post draft per network is prepared under the news item – with a tracked link and the image. You copy and post it yourself; the site never posts anywhere.')) ?></span>
	</div>
</div>
<?php
$field('article_outline', 'News table of contents from subheadings', 'flag', 'News items with at least three subheadings get a clickable outline above the text.');
$field('related_news_auto', 'Related news', 'flag', 'Similar news by tags and category is offered below a news item.');
?>
<?php
$field('link_check', 'Look for broken links', 'flag', 'In the background, one news item every five minutes. The result is in News → Broken links.');
$field('page_cache', 'Page cache', 'flag', 'Finished pages are served to visitors from memory – the site is faster and copes with traffic peaks. Leave it on.');
?>
</details>
