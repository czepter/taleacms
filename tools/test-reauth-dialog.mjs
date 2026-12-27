// Talea – the confirmation dialog of protected changes, in Chrome (run by tests/Browser/BrowserWalkTest.php::testProtectedChangesAskInADialog,
// TALEA-148). The server decides alone; this walk is about the dialog: it opens when the form is sent and only then, it never leads into a
// dead end after a wrong password, nothing the person chose is lost by opening it, and a browser without scripts can still confirm.
// Env: BASE, PASSWORD, CHROME, NODE_PATH, MODE (settings | sites | users | actions | emptyconfirm), ARCHIVE (a file to choose, MODE=sites), ROOT (the installation's folder, MODE=actions), SHOTS (a folder for screenshots).
// Fails on any script or console error.
import { execFileSync } from 'node:child_process';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { createRequire } from 'node:module';
import { gunzipSync } from 'node:zlib';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { BASE, PASSWORD, CHROME, MODE = 'settings', ARCHIVE, SHOTS, ROOT } = process.env;

const browser = await chromium.launch({ executablePath: CHROME, headless: true });
const failures = [];
let listening = true; // off while a walk leaves for a page that is not under test
const check = (ok, message) => { console.log(`  ${ok ? 'ok  ' : 'FAIL'}  ${message}`); if (!ok) { failures.push(message); } };

/** A signed-in browser. stale: the sign-in is the "stay signed in" kind – no proof of the password in the session, so protected changes ask. */
async function open({ stale = false, javaScript = true, viewport = { width: 1280, height: 900 }, colorScheme = 'light' } = {}) {
  const context = await browser.newContext({ viewport, locale: 'en-GB', javaScriptEnabled: javaScript, colorScheme });
  const page = await context.newPage();
  page.on('pageerror', (e) => listening && failures.push(`script error: ${e.message}`));
  page.on('console', (m) => { if (listening && m.type() === 'error' && !/Failed to load resource/.test(m.text())) { failures.push(`console: ${m.text()}`); } });
  page.on('dialog', (d) => { if (d.type() === 'beforeunload') { d.accept(); return; } failures.push(`a native dialog opened: ${d.message()}`); d.dismiss(); }); // leaving a changed form is the browser's own question // no window.confirm in the administration
  await page.goto(`${BASE}/admin.php`);
  if (!(await page.locator('input[name="username"]').count())) { console.log(`  the sign-in page is not there: ${page.url()} ${(await page.locator('body').innerText()).slice(0, 300)}`); }
  await page.fill('input[name="username"]', 'admin');
  await page.fill('input[name="password"]', PASSWORD);
  if (stale) { await page.check('input[name="remember"]'); }
  await Promise.all([page.waitForNavigation(), page.press('input[name="password"]', 'Enter')]);
  if (stale) { // the session ends, "stay signed in" brings the person back without a proof
    await page.waitForLoadState('networkidle');
    await page.goto('about:blank'); // nothing of the old page is still on its way: a late request would start a second session and its token
    await context.clearCookies({ name: 'talea' });
  }
  return page;
}
const shot = async (page, name) => { if (SHOTS) { await page.screenshot({ path: `${SHOTS}/reauth-${name}.png` }); } };
const visit = (page, path) => page.goto(`${BASE}${path}`, { waitUntil: 'networkidle' });
const stored = (page, name) => page.evaluate(async (n) => (await (await fetch(`/admin.php?module=settings&tab=mail`)).text()).includes(n), name);

/** The file of the installation behind a download (backups and exports keep their name in storage/). */
function serverFile(name, dir = `${ROOT}/storage`) {
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const found = entry.isDirectory() ? serverFile(name, `${dir}/${entry.name}`) : (entry.name === name ? `${dir}/${name}` : null);
    if (found) { return found; }
  }
  return null;
}

/** The downloaded file is whole and readable: the size the server announced, a ZIP or gzip that tests clean, and the same bytes as the
 *  installation's own file (the media ZIP is packed for the request and removed after it: its entries are compared with media/ instead). */
async function complete(name, download, size) {
  const file = await download.path();
  const got = readFileSync(file);
  const told = `${download.suggestedFilename()}, ${got.length} bytes`;
  check(await download.failure() === null && got.length > 0 && got.length === size, `${name}: ${told} of ${size} announced`);
  if (download.suggestedFilename().endsWith('.zip')) {
    execFileSync('unzip', ['-tqq', file]);
    const entries = execFileSync('unzip', ['-Z1', file], { encoding: 'utf8' }).split('\n').filter((e) => e !== '' && !e.endsWith('/'));
    check(entries.length > 0, `${name}: the ZIP tests clean (unzip -t), ${entries.length} entries`);
    if (!serverFile(download.suggestedFilename())) {
      const differ = entries.filter((e) => !execFileSync('unzip', ['-p', file, e], { maxBuffer: 1 << 28 }).equals(readFileSync(`${ROOT}/${e.startsWith('media/') ? e : `media/${e}`}`)));
      check(differ.length === 0, `${name}: every entry has the bytes of its file in media/${differ.length ? ` (not ${differ.join(', ')})` : ''}`);
      return;
    }
  } else if (download.suggestedFilename().endsWith('.gz')) {
    execFileSync('gzip', ['-t', file]);
    const sql = gunzipSync(got).toString('utf8');
    check(sql.trimEnd().endsWith(';'), `${name}: the gzip tests clean (gzip -t), ${sql.length} characters of SQL to the last statement`);
  }
  const own = serverFile(download.suggestedFilename());
  check(own !== null && got.equals(readFileSync(own)), `${name}: byte for byte the file on the server (${own ? statSync(own).size : 'missing'} bytes)`);
}

/** Every download behind a dialog: without a confirmation or with a wrong password no file leaves – neither through the dialog nor by a
 *  request past it; confirmed, by the mouse and by Enter, the whole file arrives, and so does the next one right after. `button` is the form
 *  id of the page's Download buttons, `id` the dialog's. */
async function downloads(name, path, button, id) {
  const page = await open({ stale: true });
  let files = 0;
  let size = null;
  page.on('download', () => { files += 1; });
  page.on('response', (r) => { if (/^attachment/.test(r.headers()['content-disposition'] ?? '')) { size = Number(r.headers()['content-length']); } });
  const download = page.locator(`button[form="${button}"]:not(.default-sending)`).first();
  const press = () => download.click();
  const isOpen = () => page.locator(`#${id}-dialog`).evaluate((d) => d.open && d.matches(':modal'));
  const arrives = async (label, confirm) => {
    const [got] = await Promise.all([page.waitForEvent('download', { timeout: 15000 }).catch(() => null), confirm()]);
    check(got !== null, `${name}: ${label}, the file arrives`);
    if (got !== null) { await complete(name, got, size); }
  };
  try {
    // in a browser of its own: the server remembers a refusal for the session, and the next page would open the dialog by itself
    const past = await open({ stale: true });
    await visit(past, path);
    const request = await past.locator(`button[form="${button}"]:not(.default-sending)`).first().evaluate((b) => ({ url: b.formAction, form: Object.fromEntries(new FormData(b.form, b)) }));
    delete request.form.current_password;
    for (const [label, password] of [['no password', null], ['a wrong password', 'not-the-password']]) {
      const answer = await past.request.post(request.url, { form: password === null ? request.form : { ...request.form, current_password: password }, maxRedirects: 0 });
      const told = answer.status() === 302 ? await (await past.request.get(new URL(answer.headers().location, request.url).href)).text() : '';
      check(!answer.headers()['content-disposition'] && told.includes('Nothing was downloaded'), `${name}: a direct request with ${label} gets no file, the server says so (${answer.status()})`);
    }
    await past.context().close();
    await visit(page, path);
    await press();
    const asked = await isOpen();
    await page.keyboard.press('Escape');
    await page.waitForTimeout(500);
    check(asked && files === 0, `${name}: asks first, and Esc sends no file`);
    await press();
    await page.fill(`#${id}-password`, 'not-the-password');
    await Promise.all([page.waitForNavigation({ timeout: 10000 }).catch(() => null), page.press(`#${id}-password`, 'Enter')]);
    check(files === 0 && (await page.locator('body').innerText()).includes('The password is not correct.'), `${name}: a wrong password reaches the server and sends no file`);
    await visit(page, path); // loaded afresh: no dialog was closed on this page
    await press();
    await page.fill(`#${id}-password`, PASSWORD);
    await arrives('confirmed by the mouse', () => page.locator(`#${id}-dialog button[type="submit"]`).click());
    await press(); // the page was loaded without a proof, so it asks again
    const again = await isOpen();
    check(again, `${name}: the next download right after asks again`);
    if (again) {
      await page.fill(`#${id}-password`, PASSWORD);
      await arrives('the next one, confirmed by Enter', () => page.press(`#${id}-password`, 'Enter'));
    }
  } catch (e) {
    check(false, `${name}: ${e.message.split('\n')[0]}`);
  }
  await page.context().close();
}

/** Makes the file a Download button needs, confirming with the password where the page asks. */
async function make(path, label, id) {
  const page = await open({ stale: true });
  await visit(page, path);
  const button = page.locator(`p > button.btn:has-text("${label}")`); // the button of the page, not the one of the closed dialog
  await button.click();
  await page.fill(`#${id}-password`, PASSWORD);
  await Promise.all([page.waitForNavigation(), page.press(`#${id}-password`, 'Enter')]);
  await page.context().close();
}

async function settings() {
  const MAIL = '/admin.php?module=settings&tab=mail';
  const dialog = (page) => page.locator('#settings-proof-dialog');
  const field = (page) => page.locator('#settings-proof-password');
  const save = (page) => page.locator('form.form p.buttons input.btn[type="submit"]');
  const setServer = async (page, host) => { await page.check('input[name="mail_mode"][value="smtp"]'); await page.fill('#smtp_host', host); };

  console.log('error 2');
  // ---- error 2: only the sender name, with a sign-in that has no proof: saved without a question
  {
    const page = await open({ stale: true });
    await visit(page, MAIL);
    await page.locator('details.advanced > summary').first().click();
    await page.fill('#mail_from_name', 'Sender from the browser');
    await Promise.all([page.waitForNavigation(), save(page).click()]);
    check(await dialog(page).evaluate((d) => !d.open), 'error 2: no dialog opens for a sender name');
    check(await page.inputValue('#mail_from_name') === 'Sender from the browser', 'error 2: the sender name is saved');
    check(!(await page.locator('body').innerText()).includes('were not changed'), 'error 2: no message about connections nobody changed');
    await page.context().close();
  }

  // ---- error 1: a wrong password, then every way out of the dialog
  {
    const page = await open({ stale: true });
    await visit(page, MAIL);
    await setServer(page, 'smtp.refused.example');
    await save(page).click();
    check(await dialog(page).evaluate((d) => d.open && d.matches(':modal')), 'a changed server opens the dialog, as a modal');
    check(await field(page).evaluate((f) => document.activeElement === f), 'the focus is in the password field');
    check((await dialog(page).locator('h2').innerText()) === 'Confirm the change', 'the title of the dialog');
    check((await dialog(page).locator('.reauth-text').innerText()) === 'These settings are especially protected.', 'the text of the dialog');
    await shot(page, 'settings-open');

    // Esc closes it and keeps what was typed; sending again opens it again
    await page.keyboard.press('Escape');
    check(await dialog(page).evaluate((d) => !d.open), 'Esc closes the dialog');
    check(await page.inputValue('#smtp_host') === 'smtp.refused.example', 'Esc keeps what was typed');
    await save(page).click();
    check(await dialog(page).evaluate((d) => d.open), 'the next save opens the dialog again');
    await dialog(page).locator('button.navigation').click();
    check(await dialog(page).evaluate((d) => !d.open) && await page.inputValue('#smtp_host') === 'smtp.refused.example', 'Cancel closes it and keeps what was typed');

    // a wrong password: the page comes back with the dialog open and the reason at the field; all that was typed is still there
    await save(page).click();
    await field(page).fill('not the password');
    await Promise.all([page.waitForNavigation(), field(page).press('Enter')]);
    check(await dialog(page).evaluate((d) => d.open && d.matches(':modal')), 'a wrong password: the dialog is open when the page comes back');
    check(await field(page).evaluate((f) => document.activeElement === f), 'a wrong password: the focus is in the field');
    check((await dialog(page).locator('[role="alert"]').innerText()) === 'The password is not correct.', 'a wrong password: the reason is at the field');
    check(await page.inputValue('#smtp_host') === 'smtp.refused.example' && await page.isChecked('input[name="mail_mode"][value="smtp"]'), 'a wrong password: the values are kept');
    await shot(page, 'settings-wrong');

    // the dead end of before: Esc, then Save again – the dialog must open (the refused value is the page's own value now)
    await page.keyboard.press('Escape');
    await save(page).click();
    check(await dialog(page).evaluate((d) => d.open), 'after a refusal every further save opens the dialog');
    // an empty password is not sent: the dialog stays, the field says it is needed
    await field(page).press('Enter');
    check(await dialog(page).evaluate((d) => d.open) && await field(page).evaluate((f) => f.matches(':invalid') && document.activeElement === f), 'an empty password: the dialog stays open and the field asks for it');

    // the right password saves it
    await field(page).fill(PASSWORD);
    await Promise.all([page.waitForNavigation(), field(page).press('Enter')]);
    check(await page.inputValue('#smtp_host') === 'smtp.refused.example', 'the right password saves the server');
    check(await dialog(page).evaluate((d) => !d.open), 'and the dialog stays shut');
    await page.context().close();
  }

  // ---- a sign-in of a moment ago is not asked; the saved server is shown as saved
  {
    const page = await open({ stale: false });
    await visit(page, MAIL);
    await setServer(page, 'smtp.fresh.example');
    await Promise.all([page.waitForNavigation(), save(page).click()]);
    check(await page.inputValue('#smtp_host') === 'smtp.fresh.example', 'a fresh sign-in saves without a question');
    await page.context().close();
  }

  // ---- by keyboard only, on a phone, dark: Tab reaches the field and the buttons, Enter confirms, Esc leaves
  for (const [name, options] of [['phone', { viewport: { width: 390, height: 800 } }], ['dark', { colorScheme: 'dark' }]]) {
    const page = await open({ stale: true, ...options });
    await visit(page, MAIL);
    await setServer(page, `smtp.${name}.example`);
    await page.focus('#smtp_host');
    await page.keyboard.press('Enter'); // Enter in a field sends the form: the first submit button saves the settings
    await dialog(page).waitFor({ state: 'visible' });
    check(await field(page).evaluate((f) => document.activeElement === f), `${name}: Enter in a field opens the dialog with the focus in the password field`);
    await page.keyboard.press('Tab');
    check(await dialog(page).evaluate((d) => d.contains(document.activeElement)), `${name}: Tab stays inside the dialog`);
    const box = await dialog(page).boundingBox();
    const view = page.viewportSize();
    check(box.x >= 0 && box.x + box.width <= view.width, `${name}: the dialog fits the width of the window`);
    await shot(page, `settings-${name}`);
    await page.keyboard.press('Escape');
    await page.context().close();
  }

  // ---- without scripts: the password is typed into the field next to the form, one send does it all
  {
    const page = await open({ stale: true, javaScript: false });
    await visit(page, MAIL);
    check(await page.locator('#settings-proof-plain-password').isVisible(), 'without scripts the password field is on the page');
    await page.locator('input[name="mail_mode"][value="smtp"]').check();
    await page.fill('#smtp_host', 'smtp.plain.example');
    await page.fill('#settings-proof-plain-password', PASSWORD);
    await Promise.all([page.waitForNavigation(), save(page).click()]);
    check(await page.inputValue('#smtp_host') === 'smtp.plain.example', 'without scripts the password confirms the change in one send');
    await page.fill('#smtp_host', 'smtp.plain-two.example');
    await Promise.all([page.waitForNavigation(), save(page).click()]);
    check(await page.inputValue('#smtp_host') === 'smtp.plain-two.example' && await dialog(page).evaluate((d) => d.open) && await page.locator('#settings-proof-password').isVisible(),
      'without scripts a send without the password brings the field back, open, with what was typed');
    await shot(page, 'settings-noscript');
    await page.fill('#settings-proof-password', PASSWORD);
    await Promise.all([page.waitForNavigation(), page.locator('#settings-proof-dialog button[type="submit"]').click()]);
    check(await page.inputValue('#smtp_host') === 'smtp.plain-two.example', 'without scripts the open dialog confirms it');
    await page.context().close();
  }
}

async function sites() {
  // ---- a file chosen for an import is not lost by opening the dialog, and Download does not ask while Restore does
  {
    const page = await open({ stale: true });
    await visit(page, '/admin.php?module=sites&action=new&from=file');
    await page.fill('#name', 'Imported site');
    await page.setInputFiles('#site-file', ARCHIVE);
    await page.locator('form.form p.buttons input.btn[type="submit"]').click();
    const dialog = page.locator('#import-proof-dialog');
    check(await dialog.evaluate((d) => d.open && d.matches(':modal')), 'the import asks in a dialog');
    check(await page.evaluate(() => document.querySelector('#site-file').files.length) === 1, 'opening the dialog keeps the chosen file');
    check((await dialog.locator('button.btn').innerText()) === 'Create site', 'the button says what it does');
    await shot(page, 'import-open');
    await page.keyboard.press('Escape');
    check(await page.evaluate(() => document.querySelector('#site-file').files.length) === 1 && await page.inputValue('#name') === 'Imported site', 'Esc keeps the file and the name');
    // an empty site needs no proof at all
    await page.check('input[name="from"][value=""]');
    await page.locator('form.form p.buttons input.btn[type="submit"]').click();
    await page.waitForTimeout(600);
    listening = false;
    check(await dialog.evaluate((d) => !d.open), 'a new empty site is made without a question');
    await page.context().close();
    listening = true;
  }
  // ---- the operators' import into a client: the same dialog, the file stays
  {
    const page = await open({ stale: true });
    await visit(page, '/admin.php?module=owners&action=import');
    await page.fill('#name', 'Imported for a client');
    await page.evaluate(() => { const to = document.querySelector('#to'); to.add(new Option('A client', 'a-client')); to.value = 'a-client'; }); // no client owner exists in this walk
    await page.setInputFiles('#file', ARCHIVE);
    await page.locator('form.form p.buttons input.btn[type="submit"]').click();
    const dialog = page.locator('#import-proof-dialog');
    check(await dialog.evaluate((d) => d.open && d.matches(':modal')), 'the operators’ import asks in a dialog');
    check((await dialog.locator('button.btn').innerText()) === 'Import as a new site', 'the button says what it does');
    check(await page.evaluate(() => document.querySelector('#file').files.length) === 1, 'opening the dialog keeps the chosen file');
    await page.context().close();
  }
}

async function users() {
  const dialog = (page) => page.locator('#user-confirm-dialog');
  const send = (page) => page.locator('form.form p.buttons input.btn[type="submit"]');
  /** Sends the form and says whether the dialog opened (it is closed again, nothing is saved either way: the password stays empty). */
  const asks = async (page, what, expected) => {
    if (!expected) {
      // no question means the form is sent: the page changes, so wait for that instead of reading a page that is on its way out
      await Promise.all([page.waitForNavigation(), send(page).click()]);
      check(await dialog(page).count() === 0 || await dialog(page).evaluate((d) => !d.open), `${what}: the dialog stays shut`);
      return false;
    }
    await send(page).click();
    const open = await dialog(page).evaluate((d) => d.open);
    check(open === expected, `${what}: the dialog opens`);
    if (open) { await page.keyboard.press('Escape'); }
    return open;
  };
  const page = await open({ stale: true });
  const edit = async () => {
    await visit(page, '/admin.php?module=users');
    await page.locator('a[href*="/admin/users/edit/"]', { hasText: /Plain author|Renamed Author/ }).first().click();
    await page.waitForLoadState('networkidle');
  };
  await edit();
  const form = new URL(page.url()).pathname;
  check(await page.locator('input[name="current_password"]:visible').count() === 0, 'no password field stands on the page');
  await page.fill('#password', 'a-new-password-for-them');
  await asks(page, 'a new password', true);
  await visit(page, form);
  await page.fill('#email', 'other@example.com');
  await asks(page, 'a new e-mail address', true);
  await visit(page, form);
  await page.check('input[name="totp_reset"]');
  await asks(page, 'a reset of the second factor', true);
  await visit(page, form);
  await page.check('input[name="admin"][value="2"]');
  await asks(page, 'a new administrator', true);
  await visit(page, form);
  await page.evaluate(() => { document.querySelector('details.advanced').open = true; });
  await page.uncheck('input[name="manual"]'); // a person made by hand has no sections of their own: the role decides
  await page.check('input[name="admin"][value="1"]');
  await asks(page, 'an editor holds every section', true);
  // the dialog sends: the right password saves the role
  await send(page).click();
  await page.fill('#user-confirm-password', PASSWORD);
  await shot(page, 'user-open');
  await Promise.all([page.waitForNavigation(), page.press('#user-confirm-password', 'Enter')]);
  check(await page.locator('body').innerText().then((t) => !t.includes('not changed') && !t.includes('not correct')), 'the right password saves the role');
  await edit();
  await page.fill('#name', 'Renamed Author');
  await Promise.all([page.waitForNavigation(), send(page).click()]);
  check((await dialog(page).count() === 0 || !(await dialog(page).evaluate((d) => d.open))), 'a new name needs no proof');
  // an editor made an author again holds less, not more: no question
  await edit();
  await page.evaluate(() => { document.querySelector('details.advanced').open = true; });
  await page.uncheck('input[name="manual"]');
  await page.check('input[name="admin"][value="0"]');
  await asks(page, 'the role goes back to an author', false);
  await page.context().close();
}

async function actions() {
  const BACKUPS = '/admin.php?module=settings&tab=backups';
  const HOOKS = '/admin.php?module=settings&tab=webhooks';
  const ask = (page) => page.locator('dialog.confirmation:not(.reauth)[open]');
  const proofOpen = (page, id) => page.locator(`#${id}-dialog`).evaluate((d) => d.open && d.matches(':modal'));
  const focusInField = (page, id) => page.locator(`#${id}-password`).evaluate((f) => document.activeElement === f);
  const restoreButton = (page, n) => page.locator('button[data-confirm][name="file"]:has-text("Restore")').nth(n);
  const pause = (ms) => new Promise((r) => setTimeout(r, ms));
  const typeHost = async (page, value) => { await page.evaluate(() => { document.querySelector('#backup_host').closest('details').open = true; }); await page.fill('#backup_host', value); };

  // ---- restoring a backup
  {
    const page = await open({ stale: true });
    await visit(page, BACKUPS);
    for (let i = 0; i < 2; i += 1) { // two backups: the second row is the one that must be restored, never the first
      await Promise.all([page.waitForNavigation(), page.locator('button:has-text("Create backup now")').click()]);
      await pause(1100);
    }
    await visit(page, BACKUPS);
    await typeHost(page, 'unsaved.example'); // a protected setting typed and not saved: a restore must never save it
    const file = await restoreButton(page, 1).getAttribute('value');
    const buttons = await page.locator('button[data-confirm][name="file"]:has-text("Restore")').count();
    check(buttons >= 2 && file !== null, 'two backups are listed');

    // the question first, then the dialog
    await restoreButton(page, 1).click();
    check(await ask(page).count() === 1 && !(await page.locator('#restore-proof-dialog').evaluate((d) => d.open)), 'Restore: the question comes first, the dialog not yet');
    await ask(page).locator('[data-yes]').click();
    check(await proofOpen(page, 'restore-proof'), 'Restore: then the dialog opens');
    check(await focusInField(page, 'restore-proof'), 'Restore: with the focus in the password field');
    check((await page.locator('#restore-proof-dialog h2').innerText()) === 'Confirm the action', 'Restore: the title');
    check((await page.locator('#restore-proof-dialog .reauth-text').innerText()) === 'This action is especially protected.', 'Restore: the text');
    check((await page.locator('#restore-proof-dialog button.btn').innerText()) === 'Restore', 'Restore: the button says what it does');
    await shot(page, 'restore-open');
    const url = page.url();
    await page.keyboard.press('Escape');
    check(!(await proofOpen(page, 'restore-proof').catch(() => false)) && page.url() === url, 'Esc: nothing happens');
    check(await page.inputValue('#backup_host') === 'unsaved.example', 'Esc: what was typed stays');

    // a wrong password: Enter in the field sends the restore, not "Save settings"
    await restoreButton(page, 1).click();
    await ask(page).locator('[data-yes]').click();
    await page.fill('#restore-proof-password', 'not-the-password');
    await Promise.all([page.waitForNavigation(), page.press('#restore-proof-password', 'Enter')]);
    const body = await page.locator('body').innerText();
    check(body.includes('Nothing was restored') && !body.includes('Settings saved'), 'wrong password: the answer is about the restore');
    check(await proofOpen(page, 'restore-proof'), 'wrong password: the dialog is open again after the load');
    check(await focusInField(page, 'restore-proof'), 'wrong password: with the focus in the field');
    check((await page.locator('#restore-proof-dialog .error-field').innerText()) === 'The password is not correct.', 'wrong password: the reason is at the field');
    check((await page.locator('#restore-proof-dialog').innerText()).includes(file), 'wrong password: the dialog names the file');
    check(await page.inputValue('#backup_host') === '', 'wrong password: no setting was saved on the way');
    await shot(page, 'restore-wrong');
    await page.keyboard.press('Escape');
    check(await page.locator('#settings-proof-dialog').evaluate((d) => !d.open), 'wrong password: the dialog of the settings stays shut');

    // asking again by the button works, and so does confirming the refused one with the right password
    await restoreButton(page, 1).click();
    await ask(page).locator('[data-yes]').click();
    check(await proofOpen(page, 'restore-proof'), 'after Esc the next click asks again');
    await page.fill('#restore-proof-password', PASSWORD);
    await Promise.all([page.waitForNavigation(), page.press('#restore-proof-password', 'Enter')]);
    const restored = await page.locator('body').innerText();
    check(restored.includes('The database has been restored') && restored.includes('The state before the restore is saved'), 'the right password restores (after a safety backup)');
    check(await page.locator('#restore-proof-dialog').evaluate((d) => !d.open), 'and the dialog stays shut');
    await page.context().close();
  }

  // ---- the other buttons of the form do not ask; "Save settings" asks as before
  {
    const page = await open({ stale: true });
    await visit(page, BACKUPS);
    // nothing changed: a list that names no default option shows its first one, and that is no change
    await Promise.all([page.waitForNavigation(), page.locator('p.buttons input.btn[type="submit"]').click()]);
    check(await page.locator('dialog[open]').count() === 0 && (await page.locator('body').innerText()).includes('Settings saved'), '"Save settings" with nothing changed asks nothing');
    await typeHost(page, 'typed.example');
    await page.locator('p.buttons input.btn[type="submit"]').click();
    check(await proofOpen(page, 'settings-proof'), '"Save settings" asks in the dialog of the settings');
    await shot(page, 'restore-save');
    await page.keyboard.press('Escape');
    // the visible button of a row: the first one in the document is the disabled, hidden default button of the download form
    const downloadButton = () => page.locator('table.listing button[form="download-form"]').first();
    await downloadButton().click();
    check(await page.locator('#restore-proof-dialog').evaluate((d) => !d.open) && await page.locator('#settings-proof-dialog').evaluate((d) => !d.open), 'Download does not ask in the restore or the settings dialog');
    check(await proofOpen(page, 'download-proof'), 'Download asks in a dialog of its own');
    await page.keyboard.press('Escape');
    await visit(page, BACKUPS);
    await Promise.all([page.waitForNavigation(), page.locator('button:has-text("Create backup now")').click()]);
    check(await page.locator('dialog[open]').count() === 0, '"Create backup now" does not ask');
    await page.context().close();
  }

  // ---- phone and dark, from the keyboard
  for (const [name, options] of [['phone', { viewport: { width: 390, height: 800 } }], ['dark', { colorScheme: 'dark' }]]) {
    const page = await open({ stale: true, ...options });
    await visit(page, BACKUPS);
    await restoreButton(page, 0).focus();
    await page.keyboard.press('Enter');
    await ask(page).locator('[data-yes]').focus();
    await page.keyboard.press('Enter');
    check(await proofOpen(page, 'restore-proof') && await focusInField(page, 'restore-proof'), `${name}: from the keyboard the dialog opens with the focus in the field`);
    const box = await page.locator('#restore-proof-dialog').boundingBox();
    check(box !== null && box.x >= 0 && box.x + box.width <= (options.viewport?.width ?? 1280), `${name}: the dialog fits the width of the window`);
    await shot(page, `restore-${name}`);
    await page.context().close();
  }

  // ---- without scripts the field sits on the page and one send restores that backup
  {
    const page = await open({ stale: true, javaScript: false });
    await visit(page, BACKUPS);
    check(await page.locator('#restore-proof-plain-password').count() === 1, 'without scripts the password field is on the page');
    await page.fill('#restore-proof-plain-password', PASSWORD);
    await Promise.all([page.waitForNavigation(), restoreButton(page, 0).click()]);
    check((await page.locator('body').innerText()).includes('The database has been restored'), 'without scripts the password restores the backup');
    await page.context().close();
  }

  // ---- the signing secret of the webhooks
  {
    const page = await open({ stale: true });
    await visit(page, HOOKS);
    await page.fill('#webhook_url', 'https://unsaved.example/hook');
    const secret = await page.inputValue('#webhook_secret');
    const button = page.locator('button[data-confirm]:has-text("Create a new secret")');
    await button.click();
    check(await ask(page).count() === 1 && !(await page.locator('#webhook-secret-proof-dialog').evaluate((d) => d.open)), 'Secret: the question comes first');
    await ask(page).locator('[data-yes]').click();
    check(await proofOpen(page, 'webhook-secret-proof') && await focusInField(page, 'webhook-secret-proof'), 'Secret: then the dialog opens with the focus in the field');
    check((await page.locator('#webhook-secret-proof-dialog h2').innerText()) === 'Confirm the action', 'Secret: the title');
    await page.keyboard.press('Escape');
    check(await page.inputValue('#webhook_secret') === secret && await page.inputValue('#webhook_url') === 'https://unsaved.example/hook', 'Esc: nothing happens, what was typed stays');

    await button.click();
    await ask(page).locator('[data-yes]').click();
    await page.fill('#webhook-secret-proof-password', 'not-the-password');
    await Promise.all([page.waitForNavigation(), page.press('#webhook-secret-proof-password', 'Enter')]);
    check((await page.locator('body').innerText()).includes('The secret was not changed') && await page.inputValue('#webhook_secret') === secret, 'wrong password: the secret stays and the page says so');
    check(await proofOpen(page, 'webhook-secret-proof') && await focusInField(page, 'webhook-secret-proof'), 'wrong password: the dialog is open again with the focus in the field');
    check((await page.locator('#webhook-secret-proof-dialog .error-field').innerText()) === 'The password is not correct.', 'wrong password: the reason is at the field');
    check(await page.inputValue('#webhook_url') === '', 'wrong password: no setting was saved on the way');
    await page.fill('#webhook-secret-proof-password', PASSWORD);
    await Promise.all([page.waitForNavigation(), page.press('#webhook-secret-proof-password', 'Enter')]);
    check(await page.inputValue('#webhook_secret') !== secret && (await page.locator('body').innerText()).includes('A new secret has been created'), 'the right password renews the secret');
    await shot(page, 'secret-done');
    await page.context().close();
  }

  // ---- the downloads of the site
  await downloads('database backup', BACKUPS, 'download-form', 'download-proof');
  await downloads('media ZIP', BACKUPS, 'media-download-form', 'media-download-proof');
  await make('/admin.php?module=transfer', 'Create export', 'export-proof');
  await downloads('site export', '/admin.php?module=transfer', 'export-download-form', 'export-download-proof');
  {
    const page = await open({ stale: true });
    await visit(page, HOOKS);
    await page.fill('#webhook_url', 'https://typed.example/hook');
    await page.locator('p.buttons input.btn[type="submit"]').click();
    check(await proofOpen(page, 'settings-proof'), '"Save settings" asks in the dialog of the settings');
    await page.context().close();
  }
  {
    const page = await open({ stale: true, javaScript: false });
    await visit(page, HOOKS);
    const secret = await page.inputValue('#webhook_secret');
    await page.fill('#webhook-secret-proof-plain-password', PASSWORD);
    await Promise.all([page.waitForNavigation(), page.locator('button[data-confirm]:has-text("Create a new secret")').click()]);
    check(await page.inputValue('#webhook_secret') !== secret, 'without scripts the password renews the secret');
    await page.context().close();
  }
  {
    // a sign-in with the password just now is not asked, the question stays
    const page = await open();
    await visit(page, HOOKS);
    const secret = await page.inputValue('#webhook_secret');
    await page.locator('button[data-confirm]:has-text("Create a new secret")').click();
    await ask(page).locator('[data-yes]').click();
    await page.waitForLoadState('networkidle');
    check(await page.inputValue('#webhook_secret') !== secret, 'someone who just signed in is not asked');
    await page.context().close();
  }
}

/** TALEA-160: confirming with an empty password and then leaving the dialog must never block the next save. */
async function emptyconfirm() {
  const ask = async (page, id, send, what) => {
    const dialog = page.locator(`#${id}-dialog`);
    for (const [leave, how] of [['Escape', 'Esc'], ['Cancel', 'Cancel']]) {
      await send.click();
      check(await dialog.evaluate((d) => d.open && d.matches(':modal')), `${what}: the dialog opens`);
      await dialog.locator('button.btn').click(); // "Save" with nothing typed: the browser says the field is needed
      check(await dialog.evaluate((d) => d.open) && await page.locator(`#${id}-password`).evaluate((f) => f.matches(':invalid')), `${what}: an empty confirmation keeps the dialog open and the field asks for it`);
      if (leave === 'Escape') { await page.keyboard.press('Escape'); } else { await dialog.locator('button.navigation').click(); }
      check(await dialog.evaluate((d) => !d.open), `${what}: ${how} closes the dialog`);
      // the dialog's close event is queued after the dialog is shut: wait for the state itself, never for a pause
      const released = await page.waitForFunction((field) => { const f = document.getElementById(field); return !f.required && !f.matches(':invalid'); }, `${id}-password`, { timeout: 5000 }).then(() => true, () => false);
      check(released, `${what}: the field is not required any more`);
      await send.click();
      check(await dialog.evaluate((d) => d.open && d.matches(':modal')), `${what}: after ${how} the next save opens the dialog again`);
      await page.keyboard.press('Escape');
    }
    // Esc asks the dialog to close before anything is queued: the field must be free in that very step, not only when the queued close event runs
    await send.click();
    await dialog.locator('button.btn').click();
    const atOnce = await dialog.evaluate((d, field) => {
      const f = document.getElementById(field);
      if (typeof d.requestClose === 'function') { d.requestClose(); } else if (d.dispatchEvent(new Event('cancel', { cancelable: true }))) { d.close(); }
      return !f.required;
    }, `${id}-password`);
    check(atOnce, `${what}: the field is free as soon as Esc asks the dialog to close`);
  };
  for (const [name, options] of [['desktop', {}], ['phone', { viewport: { width: 390, height: 800 } }]]) {
    const page = await open({ stale: true, ...options });
    await visit(page, '/admin.php?module=settings&tab=mail');
    await page.check('input[name="mail_mode"][value="smtp"]');
    await page.fill('#smtp_host', 'smtp.empty.example');
    await ask(page, 'settings-proof', page.locator('form.form p.buttons input.btn[type="submit"]'), `Mail, ${name}`);
    await shot(page, `empty-${name}`);
    await page.context().close();
  }
  {
    const page = await open({ stale: true });
    await visit(page, '/admin.php?module=connectors');
    await page.evaluate(() => { document.querySelector('#save-bing-dialog').closest('details').open = true; });
    await ask(page, 'save-bing', page.locator('form:has(#save-bing-dialog) p.buttons button[type="submit"]'), 'Bing');
    await page.context().close();
  }
}

try {
  await ({ settings, sites, users, actions, emptyconfirm }[MODE] ?? settings)();
} catch (e) {
  failures.push(`the walk stopped: ${e.message.split('\n').slice(0, 4).join(' ')}`);
} finally {
  await browser.close();
}

if (failures.length > 0) {
  console.error(failures.map((f) => `FAIL  ${f}`).join('\n'));
  process.exit(1);
}
console.log(`ok   the confirmation dialog (${MODE})`);
