// Talea – forms with a CAPTCHA widget (Turnstile, hCaptcha) wait for its token before they send (run by
// tests/Browser/BrowserWalkTest.php::testFormsWaitForTheCaptchaToken). The provider's script is replaced by tests/Fixtures/captcha/fake-widget.js
// (the request is intercepted); the site checks tokens at the fake verification (TALEA_CAPTCHA_VERIFY). Each scenario counts the POSTs a
// form makes and reads where the browser ends up.
// Env: BASE, CHROME, NODE_PATH, FAKE (path of fake-widget.js), PROVIDER (turnstile, the default, or hcaptcha), ONLY (optional: scenarios whose name contains it), SHOTS (optional folder
// for screenshots of the waiting state and the message, light and dark, 1440 and 390 px wide), PHASE ('view': only the scenarios of the waiting
// status in view, on pages with a sticky header and a sign-up in the footer, which the PHP test adds after the other runs).
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { BASE, CHROME, FAKE, ONLY, SHOTS, PHASE } = process.env;
const PROVIDER = process.env.PROVIDER || 'turnstile';
const fake = readFileSync(FAKE, 'utf8');
const failures = [];
const PROVIDER_SCRIPT = /challenges\.cloudflare\.com\/turnstile|js\.hcaptcha\.com/;

const browser = await chromium.launch({ executablePath: CHROME, headless: true });
let visitor = PHASE === 'view' ? 200 : (PROVIDER === 'hcaptcha' ? 100 : 0);

// the fake provider script of a page (again, with other settings, mid-scenario: a reload then fetches the new one)
async function widget(page, settings) {
  await page.unroute(PROVIDER_SCRIPT);
  await page.route(PROVIDER_SCRIPT, (route) => (settings === 'blocked'
    ? route.abort('blockedbyclient')
    : route.fulfill({ status: 200, contentType: 'text/javascript', body: `window.TL_FAKE_CAPTCHA = ${JSON.stringify({ provider: PROVIDER, ...settings })};\n${fake}` })));
}

/**
 * A page whose provider script is the fake (or blocked, 'blocked'), whose POSTs are recorded. `settings` go in front of the fake script.
 */
async function scenario(name, settings, run, options = {}) {
  if (ONLY && !name.includes(ONLY)) { return; }
  if ((options.provider ?? 'turnstile') !== PROVIDER) { return; }
  if ((PHASE === 'view') !== !!options.view) { return; }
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
  await widget(page, settings);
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
  const topic = f.locator('input[type=radio][name]');
  if (await topic.count()) { await topic.nth(1).check(); }
  const consent = f.locator('.tl-field-consent input');
  if (await consent.count()) { await consent.check(); }
}
// what image/captcha.js keeps of a send in this tab
const copies = (page) => page.evaluate(() => Object.keys(sessionStorage).filter((k) => k.startsWith('tl-refused-')));
// the booking with a choice: the second service, a named person, the first free time next month; returns the chosen slot
async function fillBooking(page, who) {
  const f = page.locator('form[data-booking]');
  await f.getByLabel(/Second consultation/).check();
  await f.getByLabel('Other Staff').check();
  await page.getByRole('button', { name: 'Next month' }).click();
  await page.locator('.tl-booking-days button:not([disabled])').first().click();
  await page.locator('.tl-booking-times button').first().click();
  await page.fill('[data-booking] [name="name"]', `${who} Person`);
  await page.fill('[data-booking] [name="email"]', `${who}@example.org`);
  await page.check('[data-booking] [name="consent"]');
  await past(page);
  return f.locator('select[name="slot"]').inputValue();
}
async function bookingKept(page, check, who) {
  const f = page.locator('form[data-booking]');
  check(await f.getByLabel(/Second consultation/).isChecked(), 'the service is not chosen again');
  check(await f.getByLabel('Other Staff').isChecked(), 'the person is not chosen again');
  check(await f.locator('[name="name"]').inputValue() === `${who} Person`, 'the name is not back');
  check(await f.locator('[name="email"]').inputValue() === `${who}@example.org`, 'the e-mail is not back');
  check(await f.locator('[name="consent"]').isChecked(), 'the consent is not back');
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
// the contact form of a refused send has everything back that a browser can give back (`when` names the load)
async function contactBack(page, check, who, when) {
  const f = form(page);
  check(await f.locator('input[type=email]').inputValue() === `${who}@example.org`, `${when}: the e-mail is not back`);
  check(await f.locator('textarea').inputValue() === `Message from ${who}.`, `${when}: the message is not back`);
  check(await f.locator('.tl-field-consent input').isChecked(), `${when}: the consent is not back`);
  check(/choose the file again/.test(await f.locator('.tl-file-again').textContent().catch(() => '')), `${when}: the file field does not say to choose the file again`);
  check(await f.locator('.tl-file-again').count() === 1, `${when}: ${await f.locator('.tl-file-again').count()} notes to choose the file again`);
  check(await f.locator('input[type=radio][name]').nth(1).isChecked(), `${when}: the chosen option (radio) is not back`);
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
    // the live region is in the form, empty, before the first send, and takes no room (a screen reader then announces the text put into it)
    const region = await form(page).evaluate((f) => {
      const status = f.querySelector('.tl-captcha-status');
      if (!status) { return null; }
      status.tlMarked = true;
      const before = f.getBoundingClientRect().height;
      const next = status.nextSibling, parent = status.parentNode;
      status.remove();
      const without = f.getBoundingClientRect().height;
      parent.insertBefore(status, next);
      return { text: status.textContent, live: status.getAttribute('aria-live'), hidden: status.hidden, display: getComputedStyle(status).display, before, without };
    });
    check(region !== null, 'no live region before the first send');
    if (region) {
      check(region.text === '' && region.live === 'polite' && !region.hidden && region.display !== 'none', `the live region before the first send: ${JSON.stringify(region)}`);
      check(Math.abs(region.before - region.without) < 0.5, `the empty live region takes ${region.before - region.without} px`);
    }
    const button = form(page).locator('button[type=submit]');
    await button.click();
    await page.waitForTimeout(400);
    check(await form(page).evaluate((f) => !!(f.querySelector('.tl-captcha-status') || {}).tlMarked), 'the text went into a new element, not into the one that was there');
    check(posts.length === 0, `sent before the token (${posts.join(', ')}, ${page.url()})`);
    check(/Checking/.test(await statusText(form(page))) && !/complete the spam check/.test(await statusText(form(page))), `no "Checking …" status: "${await statusText(form(page))}"`);
    check(await statusOf(form(page)).getAttribute('aria-live') === 'polite', 'the status is no live region');
    check(await button.getAttribute('aria-disabled') === 'true', 'the button is not marked unavailable while it waits');
    check(/^BUTTON:/.test(await activeName(page)), `the focus left the button: ${await activeName(page)}`);
    check((await copies(page)).length === 1, 'no copy of the send was kept');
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
    await page.waitForLoadState('load');
    check((await copies(page)).length === 0, `the copy of a send that went through is still there: ${await copies(page)}`);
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
    await contactBack(page, check, 'refused', 'first load');
    check((await copies(page)).length === 1, `the copy is not kept while the page shows the refusal: ${await copies(page)}`);
  });

  // 10b. Two sign-ups on one page: the refused one gets its address back, never the other one.
  await scenario('two sign-ups: a refused one comes back into its own form only', { mode: 'instant', forged: true }, async ({ page, check }) => {
    await page.goto(`${BASE}/captcha-news-two`);
    const signups = page.locator('main form.tl-newsletter');
    check(await signups.count() === 2, `${await signups.count()} sign-ups on the page`);
    await signups.nth(1).locator('input[type=email]').fill('second-news@example.org');
    await past(page);
    await signups.nth(1).locator('button[type=submit]').click();
    await page.waitForURL(/subscription=/);
    await page.waitForLoadState('load');
    check(result(page) === 'captcha', `the forged token was not refused: ${page.url()}`);
    check(await signups.nth(1).locator('input[type=email]').inputValue() === 'second-news@example.org', 'the second sign-up did not get its address back');
    const filled = await page.locator('form.tl-newsletter input[type=email]').evaluateAll((els) => els.filter((e) => e.value !== '').length);
    check(filled === 1, `${filled} sign-ups were filled in`);
    check(await page.locator('.tl-newsletter-notice').count() === 1 && await signups.nth(1).locator('.tl-newsletter-notice').count() === 1, 'the message is not at the second sign-up only');
  });

  // 10c. A booking refused by the server: service, person, day and time come back with the contact.
  await scenario('refused booking: service, person and time come back', { mode: 'instant', forged: true }, async ({ page, check }) => {
    await page.goto(`${BASE}/booking-test`);
    const slot = await fillBooking(page, 'again');
    check(slot !== '', 'no time chosen');
    await page.locator('[data-booking] button[type=submit]').click();
    await page.waitForURL(/result=/);
    check(result(page) === 'captcha', `the forged token was not refused: ${page.url()}`);
    const f = page.locator('form[data-booking]');
    await page.waitForFunction(() => { const s = document.querySelector('form[data-booking] select[name="slot"]'); return !!s && s.value !== ''; }, null, { timeout: 8000 }).catch(() => {});
    check(await f.locator('select[name="slot"]').inputValue() === slot, `the time is not chosen again: "${await f.locator('select[name="slot"]').inputValue()}" instead of "${slot}"`);
    check(await f.locator('[data-selected]').isVisible(), 'the chosen time is not shown');
    check(await f.locator(`.tl-booking-days button[data-day="${slot.slice(0, 10)}"]`).getAttribute('aria-pressed') === 'true', 'the day is not marked');
    await bookingKept(page, check, 'again');
  });

  // 10d. The same, but the time was taken meanwhile (the free times the page asks for no longer have it): it says so, the rest stays.
  await scenario('refused booking: a time taken meanwhile is said, the rest stays', { mode: 'instant', forged: true }, async ({ page, check }) => {
    let taken = '';
    await page.route('**/_booking/slots**', async (route) => {
      if (!taken) { return route.continue(); }
      const answer = await route.fetch();
      const data = await answer.json();
      data.slots = (data.slots || []).filter((time) => time !== taken.slice(11));
      return route.fulfill({ response: answer, json: data });
    });
    await page.goto(`${BASE}/booking-test`);
    const slot = await fillBooking(page, 'taken');
    taken = slot;
    await page.locator('[data-booking] button[type=submit]').click();
    await page.waitForURL(/result=/);
    check(result(page) === 'captcha', `the forged token was not refused: ${page.url()}`);
    const f = page.locator('form[data-booking]');
    const note = f.locator('.tl-booking-times .tl-booking-error');
    await note.waitFor({ timeout: 8000 }).catch(() => {});
    check(/just been taken/.test(await note.textContent().catch(() => '')), 'no word that the time was taken');
    check(await note.getAttribute('role').catch(() => '') === 'alert', 'the note is not announced');
    check(await f.locator('select[name="slot"]').inputValue() === '', 'a time is chosen that is not free');
    check(await f.locator('.tl-booking-times button').count() > 0, 'the other free times of the day are not offered');
    await bookingKept(page, check, 'taken');
  });

  // 10e. A form that goes to a thank-you page: the copy of the send is gone there.
  await scenario('thank-you page: the copy of the send is gone', { mode: 'instant' }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-thanked`);
    await form(page).locator('input[type=email]').fill('thanks@example.org');
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForURL(/sent=/);
    await page.waitForLoadState('load');
    check(new URL(page.url()).pathname.includes('captcha-thanks') && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
    check(await page.locator('script[src*="/image/web.js"]').count() === 1, 'the thank-you page has no image/web.js');
    check((await copies(page)).length === 0, `the copy is still there: ${await copies(page)}`);
  });

  // 10f. The refused page reloaded (as its message says): the same comes back, twice; then a send with a good token goes once and the copy is gone.
  await scenario('refused, reloaded twice: entries back each time, then one send', { mode: 'instant', forged: true }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'reload');
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForURL(/result=/);
    check(result(page) === 'captcha', `the forged token was not refused: ${page.url()}`);
    await contactBack(page, check, 'reload', 'first load');
    for (const n of [1, 2]) {
      await page.reload();
      await page.waitForLoadState('load');
      await contactBack(page, check, 'reload', `reload ${n}`);
      check((await copies(page)).length === 1, `reload ${n}: ${(await copies(page)).length} copies`);
    }
    await widget(page, { mode: 'instant' });
    await page.reload();
    await page.waitForLoadState('load');
    await contactBack(page, check, 'reload', 'reload 3');
    const before = posts.length;
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForURL(/result=ok/);
    await page.waitForLoadState('load');
    check(posts.length - before === 1, `${posts.length - before} POSTs after the reload`);
    check((await copies(page)).length === 0, `the copy stays after a successful send: ${await copies(page)}`);
    // the same page opened again in this tab: an empty form
    await page.goto(`${BASE}/captcha-form`);
    await page.waitForLoadState('load');
    const f = form(page);
    check(await f.locator('input[type=email]').inputValue() === '' && await f.locator('textarea').inputValue() === '', 'the next visit after the send shows the old text');
    check(!(await f.locator('.tl-field-consent input').isChecked()), 'the next visit after the send has the consent ticked');
    check(!(await f.locator('input[type=radio][name]').nth(1).isChecked()), 'the next visit after the send has the option chosen');
    check(await f.locator('.tl-file-again').count() === 0, 'the next visit after the send asks for the file again');
    check((await copies(page)).length === 0, `the next visit after the send has a copy: ${await copies(page)}`);
  });

  // 10g. A refused sign-up reloaded: the address comes back; on another page the copy goes, and the refused address then brings nothing back.
  await scenario('refused sign-up, reloaded: the address back, gone on another page', { mode: 'instant', forged: true }, async ({ page, check }) => {
    await page.goto(`${BASE}/captcha-news`);
    const signup = page.locator('main form.tl-newsletter');
    await signup.locator('input[type=email]').fill('reload-news@example.org');
    await past(page);
    await signup.locator('button[type=submit]').click();
    await page.waitForURL(/subscription=/);
    await page.waitForLoadState('load');
    check(result(page) === 'captcha', `the forged token was not refused: ${page.url()}`);
    const refusedAt = page.url();
    check(await signup.locator('input[type=email]').inputValue() === 'reload-news@example.org', 'the address is not back');
    for (const n of [1, 2]) {
      await page.reload();
      await page.waitForLoadState('load');
      check(await signup.locator('input[type=email]').inputValue() === 'reload-news@example.org', `reload ${n}: the address is not back`);
    }
    await page.goto(`${BASE}/captcha-form`);
    await page.waitForLoadState('load');
    check((await copies(page)).length === 0, `the copy stays on another page: ${await copies(page)}`);
    await page.goto(refusedAt);
    await page.waitForLoadState('load');
    check(await signup.locator('input[type=email]').inputValue() === '', 'the address came back after another page');
  });

  // 10h. A refused booking reloaded: service, person, day and time come back again; then one send with a good token, and the copy is gone.
  await scenario('refused booking, reloaded: service, person and time back, then one send', { mode: 'instant', forged: true }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/booking-test`);
    const slot = await fillBooking(page, 'rebook');
    await page.locator('[data-booking] button[type=submit]').click();
    await page.waitForURL(/result=/);
    check(result(page) === 'captcha', `the forged token was not refused: ${page.url()}`);
    await widget(page, { mode: 'instant' });
    await page.reload();
    await page.waitForLoadState('load');
    const f = page.locator('form[data-booking]');
    await page.waitForFunction(() => { const s = document.querySelector('form[data-booking] select[name="slot"]'); return !!s && s.value !== ''; }, null, { timeout: 8000 }).catch(() => {});
    check(await f.locator('select[name="slot"]').inputValue() === slot, `reload: the time is not chosen again: "${await f.locator('select[name="slot"]').inputValue()}" instead of "${slot}"`);
    check(await f.locator(`.tl-booking-days button[data-day="${slot.slice(0, 10)}"]`).getAttribute('aria-pressed').catch(() => '') === 'true', 'reload: the day is not marked');
    await bookingKept(page, check, 'rebook');
    const before = posts.length;
    await past(page);
    await f.locator('button[type=submit]').click();
    await page.waitForURL((url) => !/result=captcha/.test(url.search));
    await page.waitForLoadState('load');
    check(posts.length - before === 1, `${posts.length - before} POSTs after the reload, ended at ${page.url()}`);
    check(await page.locator('[data-sent]').count() === 1, `no booking confirmation: ${page.url()}`);
    check((await copies(page)).length === 0, `the copy stays after a successful booking: ${await copies(page)}`);
    // the booking page opened again in this tab: nothing chosen, nothing typed
    await page.goto(`${BASE}/booking-test`);
    await page.waitForLoadState('load');
    const again = page.locator('form[data-booking]');
    check(!(await again.getByLabel(/Second consultation/).isChecked()) && !(await again.getByLabel('Other Staff').isChecked()), 'the next visit after the booking has the service or person chosen');
    check(await again.locator('[name="name"]').inputValue() === '' && await again.locator('[name="email"]').inputValue() === '', 'the next visit after the booking shows the old contact');
    check(!(await again.locator('[name="consent"]').isChecked()), 'the next visit after the booking has the consent ticked');
    check(await again.locator('select[name="slot"]').inputValue() === '', 'the next visit after the booking has a time chosen');
    check((await copies(page)).length === 0, `the next visit after the booking has a copy: ${await copies(page)}`);
  });

  // 10h2. A refused sign-up reloaded twice, then sent with a good token: the next visit of the page has an empty field and no copy.
  await scenario('refused sign-up, reloaded, then sent: the next visit is empty', { mode: 'instant', forged: true }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-news`);
    const signup = page.locator('main form.tl-newsletter');
    await signup.locator('input[type=email]').fill('later-news@example.org');
    await past(page);
    await signup.locator('button[type=submit]').click();
    await page.waitForURL(/subscription=/);
    check(result(page) === 'captcha', `the forged token was not refused: ${page.url()}`);
    await widget(page, { mode: 'instant' });
    for (const n of [1, 2]) {
      await page.reload();
      await page.waitForLoadState('load');
      check(await signup.locator('input[type=email]').inputValue() === 'later-news@example.org', `reload ${n}: the address is not back`);
    }
    const before = posts.length;
    await past(page);
    await signup.locator('button[type=submit]').click();
    await page.waitForURL(/subscription=ok/);
    await page.waitForLoadState('load');
    check(posts.length - before === 1, `${posts.length - before} POSTs after the reload`);
    check((await copies(page)).length === 0, `the copy stays after a successful sign-up: ${await copies(page)}`);
    await page.goto(`${BASE}/captcha-news`);
    await page.waitForLoadState('load');
    check(await signup.locator('input[type=email]').inputValue() === '', 'the next visit after the sign-up shows the old address');
    check((await copies(page)).length === 0, `the next visit after the sign-up has a copy: ${await copies(page)}`);
  });

  // 10h3. A copy older than ten minutes is not put back and goes with the next load, also on the page of its refusal.
  await scenario('a copy older than ten minutes: not put back, removed', { mode: 'instant', forged: true }, async ({ page, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'aged');
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForURL(/result=/);
    await page.waitForLoadState('load');
    const stored = await page.evaluate(() => Object.keys(sessionStorage).filter((k) => k.startsWith('tl-refused-')).map((k) => JSON.parse(sessionStorage.getItem(k))));
    check(stored.length === 1 && typeof stored[0].at === 'number' && Math.abs(stored[0].at - Date.now()) < 60000, `the copy has no time of its own: ${JSON.stringify(stored)}`);
    // the copy written eleven minutes ago (the clock of the page moved on instead: the same for the script)
    await page.evaluate(() => Object.keys(sessionStorage).filter((k) => k.startsWith('tl-refused-')).forEach((k) => {
      const copy = JSON.parse(sessionStorage.getItem(k));
      copy.at = Date.now() - 11 * 60 * 1000;
      sessionStorage.setItem(k, JSON.stringify(copy));
    }));
    await page.reload();
    await page.waitForLoadState('load');
    const f = form(page);
    check(!(await f.locator('.tl-field-consent input').isChecked()), 'the consent of an old copy is put back');
    check(await f.locator('.tl-file-again').count() === 0, 'an old copy asks for the file again');
    check((await copies(page)).length === 0, `the old copy stays: ${await copies(page)}`);
  });

  // 10i. The same form twice on one page (a component placed twice): neither keeps a copy, also after a reload of the refusal. The page is the
  // contact page with its form printed twice by the test (an anchor or element id is unique within one build).
  await scenario('same form twice: a refusal fills neither, also after a reload', { mode: 'instant', forged: true }, async ({ page, check }) => {
    await page.route((url) => url.pathname === '/captcha-form', async (route) => {
      if (route.request().method() !== 'GET') { return route.continue(); }
      const answer = await route.fetch();
      const html = await answer.text();
      const twice = html.replace(/<form[^>]* data-form="[\s\S]*?<\/form>/, (f) => f + f);
      return route.fulfill({ response: answer, body: twice });
    });
    await page.goto(`${BASE}/captcha-form`);
    check(await form(page, 1).count() === 1 && await form(page, 0).getAttribute('data-form') === await form(page, 1).getAttribute('data-form'), 'not the same form twice');
    await fillContact(page, 0, 'twice');
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForURL(/result=/);
    check(result(page) === 'captcha', `the forged token was not refused: ${page.url()}`);
    // typed text is image/forms.js's own (it keeps a builder form's answers by form): what only this copy puts back is looked at
    for (const when of ['first load', 'reload']) {
      if (when === 'reload') { await page.reload(); }
      await page.waitForLoadState('load');
      const ticked = await page.locator('form[data-form] .tl-field-consent input').evaluateAll((els) => els.filter((e) => e.checked).length);
      check(ticked === 0, `${when}: the consent was ticked in ${ticked} forms`);
      check(await page.locator('.tl-file-again').count() === 0, `${when}: a form says to choose the file again`);
      check((await copies(page)).length === 0, `${when}: a copy was kept: ${await copies(page)}`);
    }
  });

  // 10j. The provider's script loads from the address image/captcha.js names.
  await scenario('the provider’s script address is used', { mode: 'instant' }, async ({ page, scripts, check }) => {
    const other = [];
    await page.route(/other\.invalid/, (route) => { other.push(route.request().url()); return route.abort(); });
    await page.goto(`${BASE}/captcha-addresses`);
    await page.locator('input[name="q"]').focus();
    await page.waitForTimeout(1500);
    check(other.length === 0, `another address was requested: ${other.join(', ')}`);
    check(scripts.length === 1, `${scripts.length} provider scripts loaded`);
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
    await page.waitForLoadState('load');
    check((await copies(page)).length === 0, 'the copy of a sign-up that went through is still there');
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
    await past(page);
    await page.locator('[data-booking] button[type=submit]').click();
    await page.waitForTimeout(300);
    check(/Checking/.test(await statusText(page.locator('[data-booking]'))), 'no status');
    await page.waitForURL(/result=/, { timeout: 15000 });
    await page.waitForLoadState();
    check(posts.length === 1 && await page.locator('.tl-booking-done').count() === 1, `${posts.length} POSTs, ended at ${page.url()}`);
    check((await copies(page)).length === 0, 'the copy of a booking that went through is still there');
  });

  // 11b. A form in a pop-up: its widget is rendered when the window opens, a late token sends it once.
  await scenario('pop-up: the widget comes with the window, a late token sends once', { mode: 'late', delay: 4000 }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-popup`);
    const win = page.locator('.tl-popup[data-popup]');
    check(await win.count() === 1, 'no pop-up on the page');
    check(await win.locator('.tl-fake-captcha').count() === 0, 'the widget of the closed window is rendered');
    await win.locator('input[type=email]').waitFor({ state: 'visible', timeout: 10000 });
    await win.locator('.tl-fake-captcha').waitFor({ timeout: 5000 });
    await win.locator('input[type=email]').fill('popup@example.org');
    await past(page);
    await win.locator('button[type=submit]').click();
    await page.waitForTimeout(300);
    check(/Checking/.test(await statusText(win)), `no "Checking …" status in the window: "${await statusText(win)}"`);
    check(posts.length === 0, 'sent before the token');
    await page.waitForURL(/result=/, { timeout: 15000 });
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  });

  // 11c. The table reservation sends by fetch: it waits for a late token and makes one request.
  // A check another script asks for (window.taleaCaptcha.ready, as image/reservation.js does): the page stays, and the live region with it.
  await scenario('live region: stays in the form after a check a script asked for', { mode: 'late', delay: 1500 }, async ({ page, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    const ok = await form(page).evaluate((f) => window.taleaCaptcha.ready(f));
    check(ok === true, 'the check did not pass');
    const region = await form(page).evaluate((f) => { const s = f.querySelector('.tl-captcha-status'); return s ? { hidden: s.hidden, display: getComputedStyle(s).display, text: s.textContent } : null; });
    check(region !== null && !region.hidden && region.display !== 'none' && region.text === '', `the live region after the check: ${JSON.stringify(region)}`);
  });
  await scenario('reservation: a late token, one request', { mode: 'late', delay: 4000 }, async ({ page, check }) => {
    const sends = [];
    page.on('request', (r) => { if (r.method() === 'POST' && new URL(r.url()).pathname.endsWith('/_reservation')) { sends.push(r.url()); } });
    await page.goto(`${BASE}/reserve-test`);
    const f = page.locator('form[data-reservation]');
    await f.locator('.tl-reservation-chip:has(input[name="day"]:not([disabled]):not([value="other"]))').nth(1).click();
    await f.locator('.tl-reservation-chip:has(input[name="time"]:not([disabled]))').first().click();
    await f.locator('input[name="name"]').fill('Table Late');
    await f.locator('input[name="email"]').fill('table-late@example.org');
    await past(page);
    await f.locator('button[type=submit][data-book]').click();
    await page.waitForTimeout(300);
    check(/Checking/.test(await statusText(f)), `no "Checking …" status: "${await statusText(f)}"`);
    check(sends.length === 0, 'sent before the token');
    await page.locator('.tl-reservation-done').waitFor({ timeout: 15000 });
    await page.waitForTimeout(500);
    check(sends.length === 1, `${sends.length} requests`);
    check(await page.locator('.tl-captcha-status[hidden]').count() === 0, 'the live region was hidden after the check');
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
  // hCaptcha runs its check when asked (execute): the visitor is asked to do something only when its challenge opens
  await scenario('hcaptcha late token, script loaded before the press: it says it checks', { mode: 'late', delay: 4000 }, async ({ page, posts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'hready', false);
    await page.waitForTimeout(1500); // the script is there (the form got focus)
    await form(page).locator('button[type=submit]').click();
    await page.waitForTimeout(400);
    const text = await statusText(form(page));
    check(/Checking/.test(text) && !/complete the spam check/.test(text), `the status while it checks: "${text}"`);
    await page.waitForURL(/result=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  }, { provider: 'hcaptcha' });

  await scenario('hcaptcha late token, script loaded after the press: it says it checks', { mode: 'late', delay: 3000 }, async ({ page, posts, check }) => {
    await page.unroute(PROVIDER_SCRIPT);
    await page.route(PROVIDER_SCRIPT, async (route) => {
      await new Promise((done) => setTimeout(done, 4000));
      await route.fulfill({ status: 200, contentType: 'text/javascript', body: `window.TL_FAKE_CAPTCHA = ${JSON.stringify({ provider: PROVIDER, mode: 'late', delay: 3000 })};\n${fake}` }).catch(() => {});
    });
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, 'hslow', false);
    await past(page);
    await form(page).locator('button[type=submit]').click();
    await page.waitForTimeout(400);
    check(/Checking/.test(await statusText(form(page))), `the status before the script: "${await statusText(form(page))}"`);
    await page.waitForFunction(() => !!window.hcaptcha, null, { timeout: 10000 });
    await page.waitForTimeout(400);
    const text = await statusText(form(page));
    check(/Checking/.test(text) && !/complete the spam check/.test(text), `the status once the script is there: "${text}"`);
    await page.waitForURL(/result=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  }, { provider: 'hcaptcha' });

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
    // the visitor solves it: no time limit
    await page.waitForTimeout(21000);
    check(/complete the spam check above/.test(await statusText(form(page))) && await statusOf(form(page)).evaluate((el) => !el.classList.contains('tl-captcha-status--error')), `the check gave up while the visitor solves it: "${await statusText(form(page))}"`);
    await form(page).getByRole('button', { name: 'I am human' }).click();
    await page.waitForURL(/result=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
  }, { provider: 'hcaptcha' });
}

// Both providers: two forms on one page load the provider's script once, and after a blocked script the next press works without a reload.
for (const provider of ['turnstile', 'hcaptcha']) {
  await scenario(`${provider}: two forms load the script once`, { mode: 'instant' }, async ({ page, scripts, check }) => {
    await page.goto(`${BASE}/captcha-two`);
    await form(page, 0).locator('input[type=email]').focus();
    await form(page, 1).locator('input[type=email]').focus();
    await page.waitForTimeout(1500);
    check(scripts.length === 1, `${scripts.length} loads of the provider's script`);
    check(await form(page, 0).locator('.tl-fake-captcha').count() === 1 && await form(page, 1).locator('.tl-fake-captcha').count() === 1, 'not one widget per form');
  }, { provider });

  await scenario(`${provider}: after a blocked script the next press sends once`, 'blocked', async ({ page, posts, scripts, check }) => {
    await page.goto(`${BASE}/captcha-form`);
    await fillContact(page, 0, `unblocked-${provider}`, false);
    await past(page);
    const button = form(page).locator('button[type=submit]');
    await button.click();
    await page.waitForTimeout(1500);
    check(/could not be loaded/.test(await statusText(form(page))), 'no message for the blocked script');
    await widget(page, { mode: 'instant' });
    const tried = scripts.length; // while it is blocked, every press or focus tries it again
    await button.click();
    await page.waitForURL(/result=/);
    check(result(page) === 'ok' && posts.length === 1, `${posts.length} POSTs, ended at ${page.url()}`);
    check(scripts.length - tried === 1, `${scripts.length - tried} loads of the provider's script after it was let through`);
  }, { provider });
}

// The waiting status after a press is in view without the visitor scrolling, below the sticky header, also when the button was at the bottom
// edge of the window; the page moves only for a status that would not be in view, and no further than it needs, and the focus stays on the button.
const VIEWS = [
  { name: 'contact form', url: '/view-form', form: (page) => page.locator('main form[data-form]'), fill: (page) => fillContact(page, 0, 'view', false) },
  { name: 'sign-up', url: '/view-news', form: (page) => page.locator('main form.tl-newsletter'), fill: (page) => page.locator('main form.tl-newsletter input[type=email]').fill('view@example.org') },
  { name: 'footer sign-up', url: '/view-news', form: (page) => page.locator('form.tl-newsletter').last(), fill: (page) => page.locator('form.tl-newsletter').last().locator('input[type=email]').fill('view-footer@example.org') },
  { name: 'booking', url: '/view-booking', form: (page) => page.locator('form[data-booking]'), fill: (page) => fillBooking(page, 'view') },
];
for (const size of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
  for (const v of VIEWS) {
    for (const place of ['bottom edge', 'middle']) {
      await scenario(`view ${size.width}: ${v.name}, button at the ${place}: the status in view`, { mode: 'late', delay: 15000 } /* the token comes after the press, also after the longer filling of a booking */, async ({ page, check }) => {
        await page.goto(`${BASE}${v.url}`);
        await v.fill(page);
        await past(page);
        const button = v.form(page).locator('button[type=submit]').last();
        await button.evaluate((b, edge) => { const r = b.getBoundingClientRect(); window.scrollBy(0, edge ? r.bottom - innerHeight + 4 : r.top - innerHeight / 2); }, place === 'bottom edge');
        await page.waitForTimeout(200);
        const before = await page.evaluate(() => scrollY);
        await button.click();
        await page.waitForTimeout(400);
        check(await v.form(page).count() === 1, `no form after the press, at ${page.url()}`);
        const m = await v.form(page).evaluate((f) => {
          const s = f.querySelector('.tl-captcha-status');
          let header = 0;
          document.querySelectorAll('body > *:not(main), body > * > header').forEach((h) => {
            const style = getComputedStyle(h);
            if (style.position !== 'sticky' && style.position !== 'fixed') { return; }
            const box = h.getBoundingClientRect();
            if (box.top <= 1 && box.bottom > header) { header = box.bottom; }
          });
          const box = s ? s.getBoundingClientRect() : null;
          const button = f.querySelectorAll('button[type=submit]');
          return { text: s ? s.textContent : '', top: box && Math.round(box.top), bottom: box && Math.round(box.bottom), header: Math.round(header), window: innerHeight, scroll: Math.round(scrollY),
            hit: !!box && !!document.elementFromPoint(box.left + 4, box.top + box.height / 2) && s.contains(document.elementFromPoint(box.left + 4, box.top + box.height / 2)),
            focus: document.activeElement === button[button.length - 1] };
        });
        check(/Checking/.test(m.text), `no "Checking …" status: ${JSON.stringify(m)}`);
        check(m.top !== null && m.top >= m.header && m.bottom <= m.window && m.hit, `the status is not in view: ${JSON.stringify(m)}`);
        check(m.focus, `the focus left the button: ${JSON.stringify(m)}`);
        if (place === 'middle') { // the page stays, unless the status would end up below the window – then it moves until the status ends at its lower edge
          const shift = m.scroll - before;
          const needed = shift > 0 && m.bottom + shift > m.window + 1 && m.bottom >= m.window - 1;
          check(Math.abs(shift) <= 1 || needed, `the page moved from ${before} to ${m.scroll}, further than the status needed: ${JSON.stringify(m)}`);
        }
      }, { view: true, viewport: size });
    }
  }
}

await browser.close();
if (failures.length) {
  console.error(failures.join('\n'));
  process.exit(1);
}
