// Talea – the confirmation dialog of protected changes, in Chrome (run by tests/Browser/BrowserWalkTest.php::testProtectedChangesAskInADialog,
// TALEA-148). The server decides alone; this walk is about the dialog: it opens when the form is sent and only then, it never leads into a
// dead end after a wrong password, nothing the person chose is lost by opening it, and a browser without scripts can still confirm.
// Env: BASE, PASSWORD, CHROME, NODE_PATH, MODE (settings | sites | users), ARCHIVE (a file to choose, MODE=sites), SHOTS (a folder for screenshots).
// Fails on any script or console error.
import { createRequire } from 'node:module';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { BASE, PASSWORD, CHROME, MODE = 'settings', ARCHIVE, SHOTS } = process.env;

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
  if (stale) { await context.clearCookies({ name: 'talea' }); } // the session ends, "stay signed in" brings the person back without a proof
  return page;
}
const shot = async (page, name) => { if (SHOTS) { await page.screenshot({ path: `${SHOTS}/reauth-${name}.png` }); } };
const visit = (page, path) => page.goto(`${BASE}${path}`, { waitUntil: 'networkidle' });
const stored = (page, name) => page.evaluate(async (n) => (await (await fetch(`/admin.php?module=settings&tab=mail`)).text()).includes(n), name);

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
    await send(page).click();
    const open = await dialog(page).evaluate((d) => d.open);
    check(open === expected, `${what}: the dialog ${expected ? 'opens' : 'stays shut'}`);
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

try {
  await ({ settings, sites, users }[MODE] ?? settings)();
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
