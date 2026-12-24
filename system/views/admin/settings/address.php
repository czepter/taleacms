<?php /** The "Address and visibility" tab: who can see the site. For the variables and the $field function see list.php. */ ?>
<fieldset>
<legend><?= e(t('Status')) ?></legend>
<div class="cards-options cards-options-text">
<?php foreach (['0' => ['Live', 'Visitors see the site.'], '1' => ['Paused', 'Visitors see the notice below; signed-in users still see the site.']] as $value => [$label, $help]): ?>
	<label class="card-option"><input type="radio" name="maintenance" value="<?= $value ?>"<?= ($values['maintenance'] === '1' ? '1' : '0') === (string) $value ? ' checked' : '' ?>><strong><?= e(t($label)) ?></strong><span><?= e(t($help)) ?></span></label>
<?php endforeach ?>
</div>
<?php $field('maintenance_text', 'Notice text', 'text', '', 'maxlength="300"'); ?>
</fieldset>
<fieldset>
<legend><?= e(t('Search engines')) ?></legend>
<?php $field('indexing', 'Allow the site in search engines', 'flag', 'Turn off only for a site under construction.'); ?>
</fieldset>
<fieldset>
<legend><?= e(t('Redirect')) ?></legend>
<?php $field('redirect_to_site_url', 'Redirect other addresses to the site address', 'flag', 'Redirects other addresses (with or without www, an old domain) to the site address. The administration, the Claude connection and preview links are excluded.'); ?>
</fieldset>
<?php if (Talea\Core\Extensions::isEnabled($app->settings(), 'short_links')): ?>
<?php $storedDomain = Talea\Core\ShortLinks::normalizeDomain($app->settings()->get('short_link_domain'), $app->settings()->get('site_url'));
$domainProblem = Talea\Core\ShortLinks::domainError($app, $storedDomain); ?>
<fieldset>
<legend><?= e(t('Short links')) ?></legend>
<?php $field('short_link_domain', 'Short-link domain', 'text', 'A second host name for short links and QR codes, e.g. go.example.com. It must point to this installation. Empty = none.', 'maxlength="260" placeholder="go.example.com" autocapitalize="none" spellcheck="false"'); ?>
<?php if ($domainProblem !== null): ?>
<p class="notice notice-warning"><?= e(t('The stored short-link domain %s is not in use: %s', $storedDomain, t($domainProblem))) ?></p>
<?php endif ?>
</fieldset>
<?php endif ?>
