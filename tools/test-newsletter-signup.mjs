// Talea – the newsletter sign-up in the browser under the product's own minimum time of the bot protection (run by
// tests/Browser/BrowserWalkTest.php::testNewsletterSignUps, which counts the stored subscribers afterwards). Each scenario counts the POSTs
// and reads where the browser ends up.
// Env: BASE, CHROME, NODE_PATH, ONLY (optional: scenarios whose name contains it).
import { createRequire } from 'node:module';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { BASE, CHROME, ONLY } = process.env;
const failures = [];
const browser = await chromium.launch({ executablePath: CHROME, headless: true });
let visitor = 0;

async function scenario(name, run, options = {}) {
  if (ONLY && !name.includes(ONLY)) { return; }
  visitor++; // a visitor of its own each
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, locale: 'en-GB', javaScriptEnabled: options.javaScript ?? true,
    extraHTTPHeaders: { 'X-Forwarded-For': `198.51.100.${visitor}` } });
  const page = await context.newPage();
  page.setDefaultTimeout(15000);
  const posts = [];
  const before = failures.length;
  page.on('request', (r) => { if (r.method() === 'POST' && r.isNavigationRequest()) { posts.push(new URL(r.url()).pathname); } });
  page.on('pageerror', (e) => failures.push(`${name}: script error: ${e.message}`));
  const check = (ok, message) => { if (!ok) { failures.push(`${name}: ${message}`); } };
  try {
    await run({ page, posts, check });
  } catch (e) {
    failures.push(`${name}: ${e.message.split('\n').slice(0, 4).join(' ')}`);
  }
  await context.close();
  console.log(`  ${failures.length === before ? 'ok   ' : 'FAIL '}  ${name}`);
}

const result = (page) => new URL(page.url()).searchParams.get('subscription') ?? '';
const TOO_FAST = /before we could check that a person is sending it/;
const ADDRESS = /Please check the e-mail address/;
// the brake of the page switched off, as if the page had no script for it: the server alone decides
const noBrake = (page) => page.evaluate(() => document.querySelectorAll('input[data-wait]').forEach((el) => el.removeAttribute('data-wait')));

// 1. Sent at once after loading, with five presses and Enter: the form waits for the minimum time and sends once.
await scenario('five presses and Enter at once: one sign-up', async ({ page, posts, check }) => {
  await page.goto(`${BASE}/signup-one`);
  const signup = page.locator('main form.tl-newsletter');
  await signup.locator('input[type=email]').fill('quick@example.org');
  const started = Date.now();
  for (let i = 0; i < 5; i++) { await signup.locator('button[type=submit]').click(); }
  await signup.locator('input[type=email]').press('Enter');
  await page.waitForURL(/subscription=/, { timeout: 15000 });
  await page.waitForLoadState('load');
  check(result(page) === 'ok', `ended at ${page.url()}`);
  check(posts.length === 1, `${posts.length} POSTs`);
  check(Date.now() - started > 2500, `sent after ${Date.now() - started} ms`);
});

// 2. The server refuses as too fast after all: the message says so, the address stays, the next send signs up once.
await scenario('refused as too fast: says so, the address stays, one sign-up on the next send', async ({ page, posts, check }) => {
  await page.goto(`${BASE}/signup-one`);
  await noBrake(page);
  const signup = page.locator('main form.tl-newsletter');
  await signup.locator('input[type=email]').fill('again@example.org');
  await signup.locator('button[type=submit]').click();
  await page.waitForURL(/subscription=/);
  await page.waitForLoadState('load');
  check(result(page) === 'too_fast', `not refused as too fast: ${page.url()}`);
  const notice = (await signup.locator('.tl-newsletter-notice').textContent().catch(() => '')) ?? '';
  check(TOO_FAST.test(notice) && !ADDRESS.test(notice), `the message: "${notice}"`);
  check(await signup.locator('input[type=email]').inputValue() === 'again@example.org', 'the address is not in the field');
  await signup.locator('button[type=submit]').click();
  await page.waitForURL(/subscription=ok/);
  check(posts.length === 2, `${posts.length} POSTs`);
});

// 3. Without JavaScript the server's refusal says that it was too fast, not that the address is wrong.
await scenario('without JavaScript: too fast says so', async ({ page, check }) => {
  await page.goto(`${BASE}/signup-one`, { waitUntil: 'domcontentloaded' }); // sent at once, within the four seconds
  const signup = page.locator('main form.tl-newsletter');
  await signup.locator('input[type=email]').fill('nojs@example.org');
  await signup.locator('button[type=submit]').click();
  await page.waitForURL(/subscription=/);
  check(result(page) === 'too_fast', `not refused as too fast: ${page.url()}`);
  const notice = (await page.locator('main form.tl-newsletter .tl-newsletter-notice').textContent().catch(() => '')) ?? '';
  check(TOO_FAST.test(notice) && !ADDRESS.test(notice), `the message: "${notice}"`);
}, { javaScript: false });

// 4. Several sign-ups on a page (above and below a contact form, one in the footer): the answer and the address come back only at the sign-up
// that was sent, also after a reload; the contact form stays as it was.
const signups = (page) => page.locator('form.tl-newsletter');
async function sentAt(page, check, n, address, when) {
  const notices = await signups(page).evaluateAll((forms) => forms.map((f) => !!f.querySelector('.tl-newsletter-notice')));
  check(JSON.stringify(notices) === JSON.stringify([0, 1, 2].map((i) => i === n)), `${when}: messages at ${JSON.stringify(notices)}`);
  check(await page.locator('.tl-newsletter-notice').count() === 1, `${when}: ${await page.locator('.tl-newsletter-notice').count()} messages on the page`);
  const values = await signups(page).evaluateAll((forms) => forms.map((f) => f.querySelector('input[type=email]').value));
  check(JSON.stringify(values) === JSON.stringify([0, 1, 2].map((i) => (i === n ? address : ''))), `${when}: addresses ${JSON.stringify(values)}`);
  check(await page.locator('form[data-form] input[type=email]').inputValue() === '', `${when}: the contact form got an address`);
}
await scenario('several sign-ups: the answer and the address at the sent one only', async ({ page, check }) => {
  await page.goto(`${BASE}/signup-many`);
  check(await signups(page).count() === 3 && await page.locator('footer form.tl-newsletter').count() === 1, 'not three sign-ups, one in the footer');
  // the one below the contact form, with an address the server does not take
  await signups(page).nth(1).locator('input[type=email]').fill('test@example');
  await signups(page).nth(1).locator('button[type=submit]').click();
  await page.waitForURL(/subscription=/);
  await page.waitForLoadState('load');
  check(result(page) === 'error', `ended at ${page.url()}`);
  check(ADDRESS.test((await signups(page).nth(1).locator('.tl-newsletter-notice').textContent().catch(() => '')) ?? ''), 'the second sign-up does not ask to check the address');
  await sentAt(page, check, 1, 'test@example', 'refused below the form');
  await page.reload();
  await page.waitForLoadState('load');
  await sentAt(page, check, 1, 'test@example', 'reloaded');
  // the footer's, sent before its time (as if without the brake): refused as too fast, then sent again
  await page.goto(`${BASE}/signup-many`);
  await noBrake(page);
  await signups(page).nth(2).locator('input[type=email]').fill('footer@example.org');
  await signups(page).nth(2).locator('button[type=submit]').click();
  await page.waitForURL(/subscription=/);
  await page.waitForLoadState('load');
  check(result(page) === 'too_fast', `ended at ${page.url()}`);
  await sentAt(page, check, 2, 'footer@example.org', 'refused in the footer');
  await page.reload();
  await page.waitForLoadState('load');
  await sentAt(page, check, 2, 'footer@example.org', 'footer reloaded');
  await signups(page).nth(2).locator('button[type=submit]').click();
  await page.waitForURL(/subscription=ok/);
  await page.waitForLoadState('load');
  const notices = await signups(page).evaluateAll((forms) => forms.map((f) => !!f.querySelector('.tl-newsletter-notice')));
  check(JSON.stringify(notices) === '[false,false,true]', `the thanks at ${JSON.stringify(notices)}`);
});

await browser.close();
if (failures.length) {
  console.error(failures.join('\n'));
  process.exit(1);
}
