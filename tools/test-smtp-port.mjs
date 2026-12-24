// Talea – the port of the own SMTP server follows the security (TALEA-150), in Chrome (run by
// tests/Browser/BrowserWalkTest.php::testSmtpPortFollowsTheSecurity): SSL/TLS moves 587 to 465, STARTTLS moves 465 to 587, an own port or "none"
// leaves the port alone, nothing moves while the page opens, and choosing a mail service sets port and security as before.
// Env: BASE, PASSWORD, CHROME, NODE_PATH. Fails on any script or console error.
import { createRequire } from 'node:module';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { BASE, PASSWORD, CHROME } = process.env;

const browser = await chromium.launch({ executablePath: CHROME, headless: true });
const failures = [];
const check = (ok, message) => { if (!ok) { failures.push(message); } };

async function open(viewport) {
  const context = await browser.newContext({ viewport, locale: 'en-GB' });
  const page = await context.newPage();
  page.on('pageerror', (e) => failures.push(`script error: ${e.message}`));
  page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) { failures.push(`console: ${m.text()}`); } });
  await page.goto(`${BASE}/admin.php`);
  await page.fill('input[name="username"]', 'admin');
  await page.fill('input[name="password"]', PASSWORD);
  await Promise.all([page.waitForNavigation(), page.press('input[name="password"]', 'Enter')]);
  await page.goto(`${BASE}/admin.php?module=settings&tab=mail`, { waitUntil: 'networkidle' });
  await page.check('input[name="mail_mode"][value="smtp"]');
  return page;
}
const state = (page) => page.evaluate(() => [document.querySelector('#smtp_encryption').value, document.querySelector('#smtp_port').value].join(' '));

try {
  for (const [name, viewport] of [['desktop', { width: 1280, height: 900 }], ['phone', { width: 390, height: 800 }]]) {
    const page = await open(viewport);
    const security = page.locator('#smtp_encryption');
    const port = page.locator('#smtp_port');
    check(await state(page) === 'tls 587', `${name}: the page opens with STARTTLS and 587, found ${await state(page)}`);

    await security.selectOption('ssl');
    check(await state(page) === 'ssl 465', `${name}: SSL/TLS moves 587 to 465, found ${await state(page)}`);
    await security.selectOption('tls');
    check(await state(page) === 'tls 587', `${name}: STARTTLS moves 465 back to 587, found ${await state(page)}`);

    await port.fill('2525');
    await security.selectOption('ssl');
    check(await state(page) === 'ssl 2525', `${name}: an own port stays when the security changes, found ${await state(page)}`);
    await security.selectOption('tls');
    check(await state(page) === 'tls 2525', `${name}: an own port stays in the other direction too, found ${await state(page)}`);

    await port.fill('');
    await security.selectOption('ssl');
    check(await state(page) === 'ssl 465', `${name}: an empty port gets 465 with SSL/TLS, found ${await state(page)}`);
    await port.fill('');
    await security.selectOption('tls');
    check(await state(page) === 'tls 587', `${name}: an empty port gets 587 with STARTTLS, found ${await state(page)}`);

    await security.selectOption('none');
    check(await state(page) === 'none 587', `${name}: "none" leaves 587 alone, found ${await state(page)}`);
    await security.selectOption('ssl');
    await security.selectOption('none');
    check(await state(page) === 'none 465', `${name}: "none" leaves 465 alone, found ${await state(page)}`);

    // by keyboard: focus the select and move with the arrow keys (the port follows each step)
    await security.selectOption('tls');
    await security.focus();
    await page.keyboard.press('ArrowDown');
    check(await state(page) === 'ssl 465', `${name}: the keyboard moves the port too, found ${await state(page)}`);

    // a mail service still sets server, port and security as before
    await page.selectOption('#smtp_provider', 'brevo');
    check(await state(page) === 'tls 587', `${name}: choosing Brevo sets STARTTLS and 587, found ${await state(page)}`);
    check(await page.inputValue('#smtp_host') !== '', `${name}: choosing Brevo fills the server`);
    await page.selectOption('#smtp_provider', 'ses');
    check(await state(page) === 'tls 587', `${name}: choosing Amazon SES sets its own combination, found ${await state(page)}`);
    await page.context().close();
  }

  // a saved combination is shown as it was saved, whatever it is: nothing moves while the page opens
  for (const [security, portValue] of [['ssl', '587'], ['tls', '465'], ['ssl', '2525'], ['none', '25'], ['tls', '587']]) {
    const page = await open({ width: 1280, height: 900 });
    await page.selectOption('#smtp_encryption', security);
    await page.fill('#smtp_port', portValue);
    await Promise.all([page.waitForNavigation(), page.click('input[type="submit"][value="Save settings"]')]);
    await page.goto(`${BASE}/admin.php?module=settings&tab=mail`, { waitUntil: 'networkidle' });
    check(await state(page) === `${security} ${portValue}`, `a saved combination stays as it was saved: ${security} ${portValue}, found ${await state(page)}`);
    await page.context().close();
  }
} catch (e) {
  failures.push(`the walk stopped: ${e.message.split('\n').slice(0, 3).join(' ')}`);
} finally {
  await browser.close();
}

if (failures.length > 0) {
  console.error(failures.map((f) => `FAIL  ${f}`).join('\n'));
  process.exit(1);
}
console.log('ok   the SMTP port follows the security');
