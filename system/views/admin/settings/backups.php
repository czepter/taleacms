<?php
/** The "Backups" tab. */
?>
<fieldset>
<legend><?= e(t('Database backups')) ?></legend>
<details class="advanced"<?= $values['remote_backup'] !== 'off' ? ' open' : '' ?>>
<summary><?= e(t('Off-site backup copies')) ?><?= $values['remote_backup'] !== 'off' ? ' – ' . e(t('on')) : '' ?></summary>
<p class="help"><?= e(t('A backup on the same server as the site does not help if you lose the hosting. Each new database backup therefore uploads itself elsewhere, and the media/ folder is copied to the same place – only new and changed files, in the background.')) ?></p>
<div class="row"><label for="remote_backup"><?= e(t('Copy to')) ?></label><select id="remote_backup" name="remote_backup">
	<option value="off"><?= e(t('nowhere')) ?></option>
	<option value="ftp"<?= $values['remote_backup'] === 'ftp' ? ' selected' : '' ?>><?= e(t('to an FTP server with FTPS encryption (another host, home NAS)')) ?></option>
	<option value="s3"<?= $values['remote_backup'] === 's3' ? ' selected' : '' ?>><?= e(t('S3 storage (Amazon S3, Backblaze B2, Wasabi, Cloudflare R2)')) ?></option>
</select></div>
<?php
$field('backup_host', 'Server', 'text', 'FTP: ftp.example.com. S3: the storage endpoint, e.g. s3.eu-central-1.amazonaws.com or s3.eu-central-003.backblazeb2.com.', 'maxlength="150" autocomplete="off"');
$field('backup_user', 'User name / access key', 'text', '', 'maxlength="190" autocomplete="off"');
?>
<div class="row"><label for="backup_password"><?= e(t('Password / secret key')) ?></label><div><input class="textfield wide" type="password" id="backup_password" name="backup_password" value="" autocomplete="new-password" placeholder="<?= $values['backup_password'] !== '' ? e(t('saved – enter a new one only to change it')) : '' ?>">
<?php if ($values['backup_password'] !== ''): ?>
	<label><input type="checkbox" name="backup_password_delete" value="1"> <?= e(t('Remove saved password')) ?></label>
<?php endif ?>
</div></div>
<?php
$field('backup_folder', 'Folder / bucket', 'text', 'FTP: folder for backups (created if missing). S3: bucket name, optionally bucket/folder.', 'maxlength="150"');
$field('backup_region', 'Region (S3 only)', 'text', 'For example eu-central-1. For Cloudflare R2 enter auto.', 'maxlength="40" style="width:180px"');
?>
<?php $field('backup_media', 'Copy the media too', 'flag', 'Uploaded images and files go to the folder media/ of the same target. A file deleted on the site stays in the copy.'); ?>
<div class="row">
	<label for="remote_backup_keep_days"><?= e(t('Keep off-site backups for (days)')) ?></label>
	<div><input class="textfield" type="number" id="remote_backup_keep_days" name="remote_backup_keep_days" min="0" max="3650" value="<?= e($values['remote_backup_keep_days']) ?>">
	<span class="help"><?= e(t('Older database backups that this site uploaded are deleted from the target after each upload; the newest one always stays. 0 = keep them all. Files this site did not upload are never deleted.')) ?></span></div>
</div>
<?php if ($remoteStatus !== ''): [$when, $how] = explode('|', $remoteStatus, 2) + [1 => '']; ?>
<p class="notice<?= $how === 'ok' ? ' notice-ok' : ' notice-error' ?>"><?= e($how === 'ok' ? t('The last copy was uploaded %s.', $when) : t('The last attempt %s failed: %s', $when, t($how))) ?></p>
<?php endif ?>
<?php if ($mediaStatus !== '' && $values['backup_media'] === '1'): $copy = Talea\Core\RemoteBackup::copyState($mediaStatus); ?>
<p class="notice<?= $copy['result'] === 'ok' ? ($copy['waiting'] === 0 ? ' notice-ok' : '') : ' notice-error' ?>"><?= e(match (true) {
    $copy['result'] === 'skipped' => t('Media: %d file(s) could not be copied, the first is %s (checked %s). Check the name and the permissions of the file and what the storage accepts, then click “Create backup now” to try again.', $copy['skipped'], Talea\Core\RemoteBackup::firstSkipped() ?: '–', $copy['at']),
    $copy['result'] !== 'ok' => t('Media: the last attempt %s failed: %s', $copy['at'], t($copy['text'])),
    $copy['waiting'] === 0 => t('Media: the copy is complete (checked %s).', $copy['at']),
    default => t('Media: %d files are still waiting – the copy continues in the background.', $copy['waiting']),
}) ?></p>
<?php endif ?>
<p class="help"><?= e(t('Save the settings, then click “Create backup now” – the copy uploads right away and you will see whether the connection works.')) ?></p>
</details>
<?php $field('auto_backups', 'Automatic backups', 'flag', 'Daily if something has changed, otherwise weekly. Runs through cron, and depending on the server also on visits to the website. The last 10 are kept.'); ?>
<p class="help"><?= e(t('Backups older than %d days are removed as well (the newest one always stays), so data you erase does not linger in them for long.', Talea\Core\Backup::MAX_AGE_DAYS)) ?></p>
<p><button class="btn" type="submit" formaction="<?= e($module->url('backup')) ?>"><?= e(t('Create backup now')) ?></button></p>
<?php if ($backups !== [] && Talea\Core\Sites::enabled() && count(Talea\Core\Sites::all($app->db())) > 1): ?>
<p class="help"><?= e(t('This install has several sites: a restore puts back every site of the install, not only this one.')) ?></p>
<?php endif ?>
<?php if ($backups !== []): ?>
<?php /* the Restore and Download buttons send the forms of views/admin/settings/backups_restore.php (each with its own dialog); a disabled first button keeps Enter in their password fields from picking the first backup */ ?>
<button type="submit" form="restore-form" class="default-sending" tabindex="-1" aria-hidden="true" disabled><?= e(t('Restore')) ?></button>
<button type="submit" form="download-form" class="default-sending" tabindex="-1" aria-hidden="true" disabled><?= e(t('Download')) ?></button>
<div class="tab-wrap">
<table class="listing">
<thead><tr><th scope="col"><?= e(t('File')) ?></th><th scope="col"><?= e(t('Created')) ?></th><th scope="col"><?= e(t('Size')) ?></th><th scope="col"><?= e(t('Actions')) ?></th></tr></thead>
<tbody>
<?php foreach ($backups as $z): ?>
<tr>
	<td><?= e($z['file']) ?></td>
	<td class="number"><?= e(format_date((new DateTimeImmutable())->setTimestamp((int) $z['time']), true)) ?></td>
	<td class="number"><?= format_count($z['size'] / 1024) ?> kB</td>
	<td class="actions"><button class="navigation" type="submit" form="download-form" formaction="<?= e($module->url('download_backup')) ?>" name="file" value="<?= e($z['file']) ?>"><?= e(t('Download')) ?></button> · <button class="navigation" type="submit" form="restore-form" formaction="<?= e($module->url('restore_backup')) ?>" name="file" value="<?= e($z['file']) ?>" data-confirm="<?= e(Talea\Core\RestoreGuard::confirmText(Talea\Core\RestoreGuard::lostSince($app->db(), (int) $z['time']), (int) $z['time'])) ?>"><?= e(t('Restore')) ?></button> · <button class="navigation danger" type="submit" formaction="<?= e($module->url('delete_backup')) ?>" name="file" value="<?= e($z['file']) ?>" data-confirm="<?= e(t('Delete backup?')) ?>"><?= e(t('Delete')) ?></button></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?php endif ?>
<p><button class="navigation" type="submit" form="media-download-form" formaction="<?= e($module->url('media_backup')) ?>"><?= e(t('Download media backup (ZIP)')) ?></button></p>
<p class="help"><?= e(t('Contains pages, news, settings and users. Uploaded images are in the media backup. Also download backups and keep them outside the server.')) ?></p>
<details class="advanced">
<summary><?= e(t('How to restore the site after losing the hosting')) ?></summary>
<ol>
	<li><?= e(t('Install Talea on the new hosting with the same table prefix (tl_ unless you changed it) and any starter site.')) ?></li>
	<li><?= e(t('Upload the latest database backup (talea-….sql.gz from your FTP or S3 copy, or a downloaded one) over FTP into storage/backups/.')) ?></li>
	<li><?= e(t('Copy the media/ folder from the same place into the root of the site.')) ?></li>
	<li><?= e(t('Here in Backups, click Restore at that backup. Then sign in with the accounts from the backup.')) ?></li>
</ol>
<p class="help"><?= e(t('Moving a site to another Talea installation without accounts and secrets is simpler with Export of the whole site and Import from Talea (Import and export).')) ?></p>
</details>
</fieldset>
<?php if (Talea\Core\Antispam::environmentSecret($app->settings()) === null): ?>
<fieldset>
<legend><?= e(t('Signing key')) ?></legend>
<p class="help"><?= e(t('The signing key signs preview links, download links and form signatures. Renew it when it may have leaked, for example after a backup or an export ended up in the wrong hands.')) ?></p>
<p><button class="navigation danger" type="submit" formaction="<?= e($module->url('new_key')) ?>" data-confirm="<?= e(t('Renew the signing key? These stop working: preview links already shared, links to protected downloads, forms that are open in a visitor\'s browser (they must be reloaded), and Custom HTML copied from this site that has not been pasted yet. Saved connections to outside services keep working.')) ?>"><?= e(t('Renew the signing key')) ?></button></p>
</fieldset>
<?php endif ?>
