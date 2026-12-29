<?php /** The "Mail" tab: from where and how the site sends e-mails. For the variables and the $field function see list.php. */ ?>
<p class="notice"><?= e(t('The site sends links for new passwords, notifications and enquiries from forms. Through your own SMTP server they end up in spam less often.')) ?></p>
<?php if (!empty($mailCopiedFrom) && $values['mail_mode'] === 'smtp'): ?>
<p class="notice"><?= e($values['mail_from'] === '' && $app->settings()->get('site_email') === ''
    ? t('The SMTP settings were copied from %s. Sender address and sender name are empty – set them for this site.', $mailCopiedFrom)
    : t('The SMTP settings were copied from %s.', $mailCopiedFrom)) ?></p>
<?php endif ?>
<fieldset>
<legend><?= e(t('Sending method')) ?></legend>
<div class="cards-options">
	<label class="card-option"><input type="radio" name="mail_mode" value="mail"<?= $values['mail_mode'] !== 'smtp' ? ' checked' : '' ?> data-toggle="smtp:0"><strong><?= e(t('Hosting server')) ?></strong><span><?= e(t('The mail() function. Nothing to set up, but with some hosts messages end up in spam.')) ?></span></label>
	<label class="card-option"><input type="radio" name="mail_mode" value="smtp"<?= $values['mail_mode'] === 'smtp' ? ' checked' : '' ?> data-toggle="smtp:1"><strong><?= e(t('Custom SMTP server')) ?></strong><span><?= e(t('A mailbox at your host, Google Workspace or a service such as Brevo, Mailgun or Amazon SES. Recommended for newsletters.')) ?></span></label>
</div>
</fieldset>
<fieldset data-section="smtp"<?= $values['mail_mode'] === 'smtp' ? '' : ' hidden' ?>>
<legend><?= e(t('SMTP server')) ?></legend>
<?php
// Core\MailServices: a mail service fills the server, port and encryption and says what the user name and password are;
// the choice shown is derived from the saved server, so a working configuration is shown as it is and saved unchanged
$serviceChoice = Talea\Core\MailServices::choice($app->settings());
$sesRegion = Talea\Core\MailServices::region($values['smtp_host']) ?: Talea\Core\MailServices::DEFAULT_REGION;
?>
<div class="row">
	<label for="smtp_provider"><?= e(t('Send through')) ?></label>
	<div><select id="smtp_provider" name="smtp_provider" data-smtp-service>
		<option value="<?= e(Talea\Core\MailServices::OTHER) ?>"<?= $serviceChoice === Talea\Core\MailServices::OTHER ? ' selected' : '' ?>><?= e(t('Other server – your host, Google Workspace…')) ?></option>
		<optgroup label="<?= e(t('Mail services with an SMTP relay')) ?>">
<?php foreach (Talea\Core\MailServices::PROVIDERS as $key => $service): ?>
		<option value="<?= e($key) ?>" data-host="<?= e(Talea\Core\MailServices::host($key, $sesRegion)) ?>" data-port="<?= $service['port'] ?>" data-encryption="<?= e($service['encryption']) ?>"<?= $serviceChoice === $key ? ' selected' : '' ?>><?= e($service['name']) ?></option>
<?php endforeach ?>
		</optgroup>
	</select>
	<span class="help"><?= e(t('A mail service fills in the server, the port and the encryption. The user name and the password stay yours to paste – the service’s SMTP credentials, not its API key unless the service says so.')) ?></span></div>
</div>
<div class="row" data-smtp-tip="ses"<?= $serviceChoice === 'ses' ? '' : ' hidden' ?>>
	<label for="smtp_ses_region"><?= e(t('Amazon SES region')) ?></label>
	<div><select id="smtp_ses_region" name="smtp_ses_region" data-smtp-region>
<?php foreach (Talea\Core\MailServices::SES_REGIONS + [$sesRegion => $sesRegion] as $region => $regionName): ?>
		<option value="<?= e($region) ?>"<?= $region === $sesRegion ? ' selected' : '' ?>><?= e($regionName . ' – ' . $region) ?></option>
<?php endforeach ?>
	</select>
	<span class="help"><?= e(t('The region where the sending domain is verified in Amazon SES – the SMTP credentials work only there.')) ?></span></div>
</div>
<?php foreach (Talea\Core\MailServices::PROVIDERS as $key => $service): ?>
<div class="notice" data-smtp-tip="<?= e($key) ?>"<?= $serviceChoice === $key ? '' : ' hidden' ?>>
	<p><strong><?= e(t('User name')) ?>:</strong> <?= e(t($service['user'])) ?></p>
	<p><strong><?= e(t('Password')) ?>:</strong> <?= e(t($service['password'])) ?></p>
	<p><strong><?= e(t('DNS records')) ?>:</strong> <?= e(t($service['dns'])) ?></p>
	<p><a href="<?= e($service['docs']) ?>" target="_blank" rel="noopener noreferrer"><?= e(t('%s: SMTP guide', $service['name'])) ?></a></p>
</div>
<?php endforeach ?>
<?php
$field('smtp_host', 'Server address', 'text', 'For example smtp.gmail.com or smtp-relay.brevo.com.', 'maxlength="120" placeholder="smtp.example.com" autocomplete="off"');
?>
<div class="row">
	<label for="smtp_encryption"><?= e(t('Security')) ?></label>
	<div><select id="smtp_encryption" name="smtp_encryption">
		<option value="tls"<?= $values['smtp_encryption'] === 'tls' ? ' selected' : '' ?>><?= e(t('STARTTLS – port 587 (most common)')) ?></option>
		<option value="ssl"<?= $values['smtp_encryption'] === 'ssl' ? ' selected' : '' ?>><?= e(t('SSL/TLS – port 465')) ?></option>
		<option value="none"<?= $values['smtp_encryption'] === 'none' ? ' selected' : '' ?>><?= e(t('none – only for a server on your own network')) ?></option>
	</select></div>
</div>
<?php
$field('smtp_port', 'Port', 'number', '', 'min="1" max="65535"');
$field('smtp_user', 'User name', 'text', 'Usually the full e-mail address of the mailbox.', 'maxlength="190" autocomplete="off"');
?>
<div class="row">
	<label for="smtp_password"><?= e(t('Password')) ?></label>
	<div><input class="textfield wide" type="password" id="smtp_password" name="smtp_password" value="" autocomplete="new-password" placeholder="<?= $values['smtp_password'] !== '' ? e(t('password is saved – enter a new one only to change it')) : '' ?>">
	<span class="help"><?= e(t('For Gmail you need an app password, not your account password. It is stored only on your site and never displayed again.')) ?></span>
<?php if ($values['smtp_password'] !== ''): ?>
	<label><input type="checkbox" name="smtp_password_delete" value="1"> <?= e(t('Remove saved password')) ?></label>
<?php endif ?>
	</div>
</div>
<?php
$field('newsletter_hourly_limit', 'Newsletters: e-mails per hour', 'number', 'Newsletters go out in batches while cron runs. Keep to the sending limit of your SMTP service – free plans often allow only a few hundred e-mails a day.', 'min="10" max="100000"');
$field('newsletter_footer', 'Newsletters: why the reader gets the e-mail', 'lines', 'Appears in the footer of every newsletter.');
?>
<?php if (($additionalLanguages = Talea\Core\Language::additional($app->settings())) !== []): ?>
<details class="advanced"<?= array_filter($additionalLanguages, fn (string $l): bool => ($values['newsletter_footer_' . $l] ?? '') !== '') !== [] ? ' open' : '' ?>>
<summary><?= e(t('The same text in other language versions')) ?></summary>
<p class="help"><?= e(t('A newsletter in a language version uses its own wording. An empty field means the same as in the default language.')) ?></p>
<?php foreach ($additionalLanguages as $l): ?>
<div class="row"><label for="newsletter_footer_<?= e($l) ?>"><?= e(t('Newsletters: why the reader gets the e-mail')) ?> (<?= e(strtoupper($l)) ?>)</label><div><textarea class="textbox" id="newsletter_footer_<?= e($l) ?>" name="newsletter_footer_<?= e($l) ?>" rows="3" lang="<?= e($l) ?>"><?= e($values['newsletter_footer_' . $l] ?? '') ?></textarea></div></div>
<?php endforeach ?>
</details>
<?php endif ?>
</fieldset>
<details class="advanced"<?= $values['mail_from'] !== '' || $values['mail_from_name'] !== '' || $values['mail_reply_to'] !== '' || $values['mail_reply_to_name'] !== '' ? ' open' : '' ?>>
<summary><?= e(t('Sender and replies')) ?></summary>
<?php
$field('mail_from', 'Sender address', 'email', 'Empty = the site e-mail. With SMTP it must be an address your mailbox is allowed to send from.');
$field('mail_from_name', 'Sender name', 'text', 'Empty = the site name.', 'maxlength="100"');
$field('mail_reply_to', 'Send replies to', 'email', 'Optional – when readers\' replies should go somewhere other than the sender.');
$field('mail_reply_to_name', 'Name for replies', 'text', 'Optional – the name shown with the reply address.', 'maxlength="100"');
?>
</details>
<p class="navigation-row"><button class="navigation" type="submit" formaction="<?= e($module->url('test_mail')) ?>"><?= e(t('Send a test e-mail to the site address')) ?></button> <span class="small-text"><?= e(t('Save the settings first – the test uses the saved values.')) ?></span></p>
<p class="help"><?= Talea\Admin\MenuPaths::links($app->url('admin.php'), t('You find the monthly report under Settings → Reports.'), ['settings']) ?></p>
<?php if (!empty($mail)): ?>
<h2><?= e(t('Recent messages')) ?></h2>
<div class="tab-wrap"><table class="listing">
<thead><tr><th scope="col"><?= e(t('Time')) ?></th><th scope="col"><?= e(t('Show to')) ?></th><th scope="col"><?= e(t('Subject')) ?></th><th scope="col"><?= e(t('Status')) ?></th></tr></thead>
<tbody>
<?php foreach ($mail as $z): ?>
<tr>
	<td class="number"><?= e(format_date($z['created_at'], true)) ?></td>
	<td><?= e($z['recipient']) ?></td>
	<td><?= e($z['subject']) ?></td>
	<td><?php if ($z['sent_at'] !== null): ?><span class="badge badge-published"><?= e(t('sent')) ?></span><?= (int) $z['attempts'] > 1 ? ' ' . e(t('on attempt %s', (int) $z['attempts'])) : '' ?><?php if ($z['error'] !== ''): ?><br><small><?= e($z['error']) ?></small><?php endif ?>
<?php elseif ($z['next_attempt_at'] !== null): ?><span class="badge badge-draft"><?= e(t('waiting for the next attempt')) ?></span> <?= e(format_date($z['next_attempt_at'], true)) ?><br><small><?= e($z['error']) ?></small>
<?php elseif ($z['error'] === \Talea\Core\Mail::WITHDRAWN): ?><span class="badge badge-draft"><?= e(t('withdrawn')) ?></span><br><small><?= e(t('Overtaken by a cancellation or an answer before it could be sent. This is not an error.')) ?></small>
<?php elseif ($z['error'] === \Talea\Core\Mail::EXPIRED): ?><span class="badge badge-draft"><?= e(t('no longer needed')) ?></span><br><small><?= e(t('Its time had passed before it could be sent. This is not an error.')) ?></small>
<?php else: ?><span class="badge badge-draft"><?= e(t('not sent')) ?></span><br><small><?= e($z['error']) ?></small><?php endif ?></td>
</tr>
<?php endforeach ?>
</tbody></table></div>
<p class="small-text"><?= e(t('A message that fails to send is retried after 5 minutes, 30 minutes, 2 and 12 hours. Records are deleted after 30 days; message content is not kept.')) ?></p>
<?php endif ?>
