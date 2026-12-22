// Talea – Enter in the public booking form never puts contact data into the address (run by
// tests/Browser/BrowserWalkTest.php::testEnterInTheBookingFormNeverPutsContactDataInTheAddress). With the script: a booking sent by Enter is a
// POST to /_booking, and Enter before a time is chosen sends nothing. Without JavaScript: the contact fields are off until a service is
// chosen with "Show free times" (a GET), then Enter sends a POST. Every navigation request address is checked for the typed values.
// Env: BASE, CHROME, NODE_PATH.
import { createRequire } from 'node:module';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { BASE, CHROME } = process.env;
const failures = [];
const check = (ok, message) => { if (!ok) { failures.push(message); } };
const FIELDS = ['name', 'email', 'phone', 'note'];
const PAGE_URL = `${BASE}/booking-test`;

const browser = await chromium.launch({ executablePath: CHROME, headless: true });

/** A page whose navigation requests are recorded; `leaks` checks that none of them carries a typed value or a contact parameter. */
async function visit(label, options, scenario) {
  const context = await browser.newContext({ viewport: { width: 1200, height: 900 }, locale: 'en-GB', ...options });
  const page = await context.newPage();
  page.setDefaultTimeout(10000);
  const sent = [];
  const typed = [];
  page.on('request', (r) => { if (r.isNavigationRequest()) { sent.push({ method: r.method(), url: r.url() }); } });
  page.on('pageerror', (e) => failures.push(`${label}: script error: ${e.message}`));
  const fill = async (who) => {
    const values = { name: `Zed ${who}`, email: `zed-${who}@example.org`, phone: '+420777123456', note: `secret-${who}` };
    for (const field of FIELDS) { await page.fill(`[data-booking] [name="${field}"]`, values[field]); typed.push(values[field]); }
    await page.check('[data-booking] [name="consent"]');
  };
  try {
    await scenario({ page, sent, fill });
  } catch (e) {
    failures.push(`${label}: ${e.message.split('\n').slice(0, 4).join(' ')}`);
  }
  for (const { url } of sent) {
    const plain = decodeURIComponent(url.replace(/\+/g, ' '));
    check(!/[?&](name|email|phone|note|consent)=/.test(url) && !typed.some((v) => plain.includes(v) || url.includes(encodeURIComponent(v))), `${label}: contact data in the address: ${url}`);
  }
  await context.close();
}

/** The POST that a press of Enter in the e-mail field must be, and the thank-you message after it. */
async function enterBooks(page, sent, label) {
  await page.waitForTimeout(5000); // the bot protection refuses a form sent sooner than 4 seconds after the page was made (Core\Antispam::MIN_SECONDS)
  const before = sent.length;
  await Promise.all([page.waitForNavigation(), page.press('[data-booking] [name="email"]', 'Enter')]);
  const first = sent[before];
  check(first && first.method === 'POST' && new URL(first.url).pathname.endsWith('/_booking'), `${label}: Enter should POST /_booking, sent ${JSON.stringify(first)}`);
  check(await page.locator('.tl-booking-done').count() === 1, `${label}: no thank-you message after Enter (${page.url()})`);
}

await visit('script, booking by Enter', {}, async ({ page, sent, fill }) => {
  await page.goto(PAGE_URL);
  await page.locator('[data-booking] input[name="service"]').first().check();
  await page.getByRole('button', { name: 'Next month' }).click(); // a whole month of free days
  await page.locator('.tl-booking-days button:not([disabled])').first().click();
  await page.locator('.tl-booking-times button').first().click();
  await fill('script');
  await enterBooks(page, sent, 'script');
});

await visit('script, no time chosen', {}, async ({ page, sent, fill }) => {
  await page.goto(PAGE_URL);
  await page.locator('[data-booking] input[name="service"]').first().check(); // without a service the browser itself refuses to send
  await page.locator('.tl-booking-days').waitFor();
  await fill('early');
  for (const field of ['name', 'email', 'phone']) {
    await page.press(`[data-booking] [name="${field}"]`, 'Enter');
    await page.waitForTimeout(500);
  }
  check(sent.length === 1, `script, no time chosen: Enter should send nothing, sent ${JSON.stringify(sent.slice(1))}`);
});

await visit('no JavaScript', { javaScriptEnabled: false }, async ({ page, sent, fill }) => {
  await page.goto(PAGE_URL);
  for (const field of [...FIELDS, 'consent']) {
    check(await page.locator(`[data-booking] [name="${field}"]`).isDisabled(), `no JavaScript: ${field} should be disabled before a service is chosen`);
  }
  check(await page.locator('[data-booking] .tl-button--primary').isDisabled(), 'no JavaScript: the booking button should be disabled before a service is chosen');
  await page.locator('[data-booking] input[name="service"]').first().check();
  await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Show free times' }).click()]);
  check(/[?&]service=/.test(page.url()), `no JavaScript: "Show free times" should put the service into the address: ${page.url()}`);
  for (const field of [...FIELDS, 'consent']) {
    check(await page.locator(`[data-booking] [name="${field}"]`).isEnabled(), `no JavaScript: ${field} should be enabled once a service is chosen`);
  }
  await page.locator('[data-booking] input[name="service"]:checked').waitFor();
  const slot = await page.locator('[data-booking] select[name="slot"] option').nth(5).getAttribute('value'); // another time than the first scenario took
  await page.selectOption('[data-booking] select[name="slot"]', slot);
  await fill('plain');
  await enterBooks(page, sent, 'no JavaScript');
});

await browser.close();
console.log(failures.length ? 'FAIL  booking: Enter' : 'ok    booking: Enter');
if (failures.length) { console.error(failures.join('\n')); process.exit(1); }
