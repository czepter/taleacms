<?php
/**
 * Who looks after the site (2.4, Settings → General → Built and looked after by): on the sign-in screen and at the foot
 * of the admin, so the client knows whom to ask.
 *
 * @var Talea\Core\App $app
 * @var bool $withLogo
 */
$s = $app->settings();
$name = $s->get('agency_name');
if ($name === '' || !Talea\Core\Agency::visible($s)) {
    return;
}
$logo = $s->get('agency_logo');
$agencyEmail = $s->get('agency_email');
$agencyEmailHref = Talea\Core\Mail::mailtoAddress($agencyEmail);
$contacts = array_filter([
    $agencyEmail !== '' ? ($agencyEmailHref !== '' ? '<a href="mailto:' . e($agencyEmailHref) . '">' . e($agencyEmail) . '</a>' : e($agencyEmail)) : '',
    $s->get('agency_phone') !== '' ? '<a href="tel:' . e(preg_replace('/[^+\d]/', '', $s->get('agency_phone'))) . '">' . e($s->get('agency_phone')) . '</a>' : '',
]);
$nameHtml = $s->get('agency_url') !== '' ? '<a href="' . e($s->get('agency_url')) . '" target="_blank" rel="noopener">' . e($name) . '</a>' : e($name);
?>
<p class="agency">
<?php if ($withLogo && $logo !== '' && is_file(TALEA_ROOT . '/' . $logo)): ?>
	<img src="<?= e($app->url($logo)) ?>" alt="" height="28">
<?php endif ?>
	<span><?= t('Website by %s', $nameHtml) ?><?= $contacts !== [] ? ' · ' . t('help: %s', implode(', ', $contacts)) : '' ?></span>
</p>
