// Talea – forms with a CAPTCHA widget (Turnstile, hCaptcha) wait for its token before they send (run by
// tests/Browser/BrowserWalkTest.php::testFormsWaitForTheCaptchaToken). The provider's script is replaced by tests/Fixtures/captcha/fake-widget.js
// (the request is intercepted); the site checks tokens at the fake verification (TALEA_CAPTCHA_VERIFY). Each scenario counts the POSTs a
// form makes and reads where the browser ends up.
// Env: BASE, CHROME, NODE_PATH, FAKE (path of fake-widget.js), PROVIDER (turnstile, the default, or hcaptcha), ONLY (optional: scenarios whose name contains it), SHOTS (optional folder
// for screenshots of the waiting state and the message, light and dark, 1440 and 390 px wide).
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { BASE, CHROME, FAKE, ONLY, SHOTS } = process.env;
const PROVIDER = process.env.PROVIDER || 'turnstile';
const fake = readFileSync(FAKE, 'utf8');
const failures = [];
const PROVIDER_SCRIPT = /challenges\.cloudflare\.com\/turnstile|js\.hcaptcha\.com/;

const browser = await chromium.launch({ executablePath: CHROME, headless: true });
let visitor = PROVIDER === 'hcaptcha' ? 100 : 0;

/**
 * A page whose provider script is the fake (or blocked, 'blocked'), whose POSTs are recorded. `settings` go in front of the fake script.
 */
async function scenario(name, settings, run, options = {}) {
  if (ONLY && !name.includes(ONLY)) { return; }
  if ((options.provider ?? 'turnstile') !== PROVIDER) { return; }
  // each scenario is a visitor of its own (the site trusts its local proxy): the limit of five sends an address is not shared
  visitor++;
  const context = await browser.newContext({ viewport: options.viewport ?? { width: 1440, height: 900 }, locale: 'en-GB', colorScheme: options.colorScheme ?? 'light',
    extraHTTPHeaders: { 'X-Forwarded-For': `203.0.113.${visitor}` } });
  const page = await context.newPage();
  page.setDefaultTimeout(15000);
  const posts = [];
  const scripts = [];
  const before = failures.length;
  page.on('request', (r) => {
    if (r.method() === 'POST' && r.isNavigationRequest()) { posts.push(new URL(r.url()).pathname); }
    if (PROVIDER_SCRIPT.test(r.url())) { scripts.push(r.url()); }
  });
  page.on('pageerror', (e) => failures.push(`${name}: script error: ${e.message}`));
  page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource|ERR_BLOCKED_BY_CLIENT/.test(m.text())) { failures.push(`${name}: console: ${m.text()}`); } });
  await page.route(PROVIDER_SCRIPT, (route) => (settings === 'blocked'
    ? route.abort('blockedbyclient')
    : route.fulfill({ status: 200, contentType: 'text/javascript', body: `window.TL_FAKE_CAPTCHA = ${JSON.stringify({ provider: PROVIDER, ...settings })};\n${fake}` })));
  const check = (ok, message) => { if (!ok) { failures.push(`${name}: ${message}`); } };
  try {
    await run({ page, posts, scripts, context, check });
  } catch (e) {
    failures.push(`${name}: ${e.message.split('\n').slice(0, 4).join(' ')}`);
  }
  await context.close();
  console.log(`  ${failures.length === before ? 'ok   ' : 'FAIL '}  ${name}`);
}

const form = (page, n = 0) => page.locator('form[data-form]').nth(n);
async function fillContact(page, n = 0, who = 'late', file = true) {
  const f = form(page, n);
  await f.locator('input[type=email]').fill(`${who}@example.org`);
  await f.locator('textarea').fill(`Message from ${who}.`);
  if (file && await f.locator('input[type=file]').count()) { await f.locator('input[type=file]').setInputFiles({ name: 'plan.txt', mimeType: 'text/plain', buffer: Buffer.from('the plan') }); }
  const consent = f.locator('.tl-field-consent input');
  if (await consent.count()) { await consent.check(); }
}
const statusOf = (scope) => scope.locator('.tl-captcha-status');
const statusText = async (scope) => ((await statusOf(scope).count()) ? (await statusOf(scope).first().textContent()) ?? '' : '');
const result = (page) => { const q = new URL(page.url()).searchParams; return q.get('result') ?? q.get('subscription') ?? ''; };
const past = (page) => page.waitForTimeout(1500); // past the shortest time the bot protection allows (TALEA_ANTISPAM_MIN=1)
const activeName = (page) => page.evaluate(() => `${document.activeElement?.tagName}:${document.activeElement?.getAttribute('name') ?? document.activeElement?.textContent?.trim()}`);
async function inputsKept(page, check, n = 0, who = 'late') {
  const f = form(page, n);
  check(await f.locator('input[type=email]').inputValue() === `${who}@example.org`, 'the e-mail was lost');
  check(await f.locator('textarea').inputValue() === `Message from ${who}.`, 'the message was lost');
  check(await f.locator('.tl-field-consent input').isChecked(), 'the consent was lost');
  check(await f.locator('input[type=file]').evaluate((el) => el.files.length) === 1, 'the chosen file was lost');
}
async function shot(page, label) {
  if (SHOTS) { await page.screenshot({ path: `${SHOTS}/${label}.png`, fullPage: false }); }
}

if (PROVIDER === 'turnstile') {
  // 1. The token comes late: the visitor presses Send before it, sees that the check runs, and the form goes exactly once by itself.
  await scenario('late token: waits, then sends once', { mode: 'late', delay: 5000 }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page);
    await past(page);
    const button = form(page).locator('button[type=submit]');
    await button.click();
    await page.waitForTimeout(400);
    check(posts.length === 0, `sent before the token (${posts.join(', ')}, ${page.url()})`);
    check(/Checking/.test(await statusText(form(page))), `no "Checking …" status: "${await statusText(form(page))}"`);
    check(await statusOf(form(page)).getAttribute('aria-live') === 'polite', 'the status is no live region');
    check(await button.getAttribute('aria-disabled') === 'true', 'the button is not marked unavailable while it waits');
    check(/^BUTTON:/.test(await activeName(page)), `the focus left the button: ${await activeName(page)}`);
    await button.click({ force: true }); // further presses while it waits
    await button.press('Enter');
    await page.waitForURL(/result=/, { timeout: 15000 });
    check(result(page) === 'ok', `ended at ${page.url()}`);
    check(posts.length === 1, `${posts.length} POSTs`);
  });

  // 2. The token is there before the press: nothing to wait for.
  await scenario('instant token: sends at once', { mode: 'instant' }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'instant');
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForURL(/result=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  });

  // 3. A double click with a token: one send.
  await scenario('double click: one send', { mode: 'instant' }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'double');
    await past(page);
    await form(page).locator('button[type=submit]').dblclick();
    await page.waitForURL(/result=/);
    await page.waitForTimeout(500);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  });

  // 4. The token never comes: after about 20 seconds a message with the next step, the button works again, nothing typed is lost, and a
  //    new press starts a new check.
  await scenario('no token: a message after 20 s, entries kept, try again', { mode: 'never' }, async ({ page, posts, check, scripts }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'never');
    await past(page);
    const button = form(page).locator('button[type=submit]');
    await button.click();
    await page.waitForTimeout(18000);
    check(!/connection/.test(await statusText(form(page))), 'the message came well before 20 seconds');
    await page.waitForTimeout(3000);
    const text = await statusText(form(page));
    check(/did not answer.*press the button again.*entries are kept/.test(text), `no message after 20 s: "${text}"`);
    check(await statusOf(form(page)).getAttribute('role') === 'alert', 'the message is not announced');
    check(await button.getAttribute('aria-disabled') !== 'true', 'the button stays unavailable');
    check(posts.length === 0, `${posts.length} POSTs`);
    await inputsKept(page, check, 0, 'never');
    await button.click();
    await page.waitForTimeout(300);
    check(/Checking/.test(await statusText(form(page))), `a new press does not start a new check: "${await statusText(form(page))}"`);
    check(scripts.length === 1, `the script was loaded ${scripts.length} times`);
  });

  // 5. The provider's script is blocked (an extension, a filter): the message comes as soon as the press shows it, nothing is lost.
  await scenario('blocked script: a message, entries kept', 'blocked', async ({ page, posts, check, scripts }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'blocked');
    await past(page);
    const button = form(page).locator('button[type=submit]');
    await button.click();
    await page.waitForTimeout(1500);
    const text = await statusText(form(page));
    check(/could not be loaded.*press the button again.*entries are kept/.test(text), `no message for a blocked script: "${text}"`);
    check(await button.getAttribute('aria-disabled') !== 'true', 'the button stays unavailable');
    check(posts.length === 0, `${posts.length} POSTs`);
    await inputsKept(page, check, 0, 'blocked');
    await button.click();
    await page.waitForTimeout(1500);
    check(scripts.length >= 2, `a new press does not try the script again (${scripts.length} loads)`);
    check(posts.length === 0, `${posts.length} POSTs after the second press`);
  });

  // 6. A token that ran out is renewed before the send, never sent (the fake verification refuses it after four seconds).
  await scenario('expired token: renewed before the send', { mode: 'expire', expireAfter: 2500 }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'expire');
    await page.waitForTimeout(4500);
    check(await page.evaluate(() => window.tlFakeCaptchaLog.join(',')).then((l) => l.includes('expired')), 'the fake token did not expire');
    await form(page).locator('button[type=submit]').click();
    await page.waitForURL(/result=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  });

  // 7. Two forms on one page: each has its own widget, token and status.
  await scenario('two forms: independent', { mode: 'late', delay: 4000 }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-two`);
    await fillContact(page, 0, 'first', false);
    await fillContact(page, 1, 'second', false);
    await past(page);
    check(await form(page, 0).locator('.tl-fake-captcha').count() === 1 && await form(page, 1).locator('.tl-fake-captcha').count() === 1, 'not one widget per form');
    await form(page, 1).locator('button[type=submit]').click();
    await page.waitForTimeout(300);
    check(/Checking/.test(await statusText(form(page, 1))), 'the second form shows no status');
    check(await statusText(form(page, 0)) === '', 'the first form shows a status it did not ask for');
    check(await form(page, 0).locator('button[type=submit]').getAttribute('aria-disabled') !== 'true', 'the first form is blocked too');
    const second = await form(page, 1).getAttribute('data-form');
    await page.waitForURL(/result=/);
    check(new URL(page.url()).searchParams.get('form') === second && result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  });

  // 8. Keyboard: Enter in a field sends; the focus stays where it was, the status is read out.
  await scenario('keyboard: Enter waits for the token, focus stays', { mode: 'late', delay: 4000 }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'keys', false);
    await form(page).locator('input[type=email]').focus();
    await past(page);
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);
    check(/Checking/.test(await statusText(form(page))), 'no status after Enter');
    check(await activeName(page) === 'INPUT:mail', `the focus moved: ${await activeName(page)}`);
    await page.waitForURL(/result=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  });

  // 9. The widget asks the visitor: the status says so, the time limit waits, the tick sends the form.
  await scenario('asking widget: the status says what to do, no time limit', { mode: 'interactive' }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'human', false);
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForTimeout(300);
    check(/complete the spam check above/.test(await statusText(form(page))), `no hint to complete the check: "${await statusText(form(page))}"`);
    await page.waitForTimeout(21000);
    check(/complete the spam check above/.test(await statusText(form(page))), 'the time limit ran out while the widget waited for the visitor');
    await form(page).getByRole('button', { name: 'I am human' }).click();
    await page.waitForURL(/result=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  });

  // 10. The server refuses after all (a token it does not accept): the page comes back with what was typed and ticked; files are named.
  await scenario('refused by the server: entries back, the file named', { mode: 'instant', forged: true }, async ({ page, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'refused');
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForURL(/result=/);
    check(result(page) === 'captcha', `the forged token was not refused: ${page.url()}`);
    const f = form(page);
    check(await f.locator('input[type=email]').inputValue() === 'refused@example.org', 'the e-mail is not back');
    check(await f.locator('textarea').inputValue() === 'Message from refused.', 'the message is not back');
    check(await f.locator('.tl-field-consent input').isChecked(), 'the consent is not back');
    check(/choose the file again/.test(await f.locator('.tl-file-again').textContent().catch(() => '')), 'the file field does not say to choose the file again');
  });

  // 11. The newsletter and the booking wait for the token as well.
  await scenario('newsletter: waits, then sends once', { mode: 'late', delay: 4000 }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-news`);
    await page.locator('main form.tl-newsletter input[type=email]').fill('news@example.org');
    await past(page);
    await page.locator('main form.tl-newsletter button[type=submit]').click();
    await page.waitForTimeout(300);
    check(/Checking/.test(await statusText(page.locator('main form.tl-newsletter'))), 'no status');
    await page.waitForURL(/subscription=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  });

  await scenario('booking: waits, then sends once', { mode: 'late', delay: 4000 }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/booking-test`);
    if (await page.locator('[data-booking] input[name="service"][type=radio]').count()) { await page.locator('[data-booking] input[name="service"]').first().check(); }
    await page.getByRole('button', { name: 'Next month' }).click();
    await page.locator('.tl-booking-days button:not([disabled])').first().click();
    await page.locator('.tl-booking-times button').first().click();
    await page.fill('[data-booking] [name="name"]', 'Zed Late');
    await page.fill('[data-booking] [name="email"]', 'zed-late@example.org');
    await page.check('[data-booking] [name="consent"]');
    await page.locator('[data-booking] button[type=submit]').click();
    await page.waitForTimeout(300);
    check(/Checking/.test(await statusText(page.locator('[data-booking]'))), 'no status');
    await page.waitForURL(/result=/, { timeout: 15000 });
    await page.waitForLoadState();
    check(posts.length === 1 && await page.locator('.tl-booking-done').count() === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  });

  // 12. The script loads only when a form comes near the screen.
  await scenario('lazy: the script loads when the form comes near', { mode: 'instant' }, async ({ page, scripts, check }) => {
    await page.goto(`${BASE}/captcha-lazy`);
    await page.waitForTimeout(1000);
    check(scripts.length === 0, 'the script loaded with a form far below');
    await form(page).scrollIntoViewIfNeeded();
    await page.waitForTimeout(800);
    check(scripts.length === 1, `the script did not load near the form (${scripts.length})`);
  });

  // screenshots of the waiting state and the message, light and dark, wide and narrow (only with SHOTS)
  if (SHOTS) {
    for (const [scheme, width] of [['light', 1440], ['dark', 1440], ['light', 390], ['dark', 390]]) {
      await scenario(`shots ${scheme} ${width}: waiting`, { mode: 'never' }, async ({ page }) => {
        await page.goto(`${BASE}/captcha-form`);
        await fillContact(page, 0, 'late');
        await past(page);
        await form(page).locator('button[type=submit]').click();
        await page.waitForTimeout(300);
        await form(page).locator('button[type=submit]').scrollIntoViewIfNeeded();
        await shot(page, `captcha-waiting-${scheme}-${width}`);
      }, { colorScheme: scheme, viewport: { width, height: 900 } });
      await scenario(`shots ${scheme} ${width}: message`, 'blocked', async ({ page }) => {
        await page.goto(`${BASE}/captcha-form`);
        await fillContact(page, 0, 'late');
        await past(page);
        await form(page).locator('button[type=submit]').click();
        await page.waitForTimeout(1200);
        await form(page).locator('.tl-captcha-status').scrollIntoViewIfNeeded();
        await shot(page, `captcha-message-${scheme}-${width}`);
      }, { colorScheme: scheme, viewport: { width, height: 900 } });
    }
  }
}

if (PROVIDER === 'hcaptcha') {
  await scenario('hcaptcha late token: waits, then sends once', { mode: 'late', delay: 4000 }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'hlate', false);
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForTimeout(300);
    check(await statusText(form(page)) !== '', 'no status');
    await page.waitForURL(/result=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  }, { provider: 'hcaptcha' });

  await scenario('hcaptcha asking: the tick sends the form', { mode: 'interactive' }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'hhuman', false);
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForTimeout(300);
    check(/complete the spam check above/.test(await statusText(form(page))), `no hint to complete the check: "${await statusText(form(page))}"`);
    await form(page).getByRole('button', { name: 'I am human' }).click();
    await page.waitForURL(/result=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  }, { provider: 'hcaptcha' });
}

await browser.close();
if (failures.length) {
  console.error(failures.join('\n'));
  process.exit(1);
}
