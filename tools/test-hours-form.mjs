// Talea – the buttons of the opening-hours exceptions in Business details, in Chrome (run by tests/Browser/BrowserWalkTest.php::testHoursExceptionButtonsAskWhenSomethingIsUnsaved):
// Delete posts the whole form but saves none of it, so it asks first while something on the page is unsaved (the confirmation dialog of
// image/admin.js, no window.confirm) and goes straight through when nothing is. Fails on any script or console error.
// Env: BASE, PASSWORD, CHROME, NODE_PATH.
import { createRequire } from 'node:module';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { BASE, PASSWORD, CHROME } = process.env;

const browser = await chromium.launch({ executablePath: CHROME, headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB' });
const page = await context.newPage();
const failures = [];
page.on('pageerror', (e) => failures.push(`script error: ${e.message}`));
page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) { failures.push(`console: ${m.text()}`); } });
page.on('dialog', (d) => { failures.push(`a native dialog opened: ${d.message()}`); d.dismiss(); }); // neither confirm() nor "leave the page?"
const check = (ok, message) => { if (!ok) { failures.push(message); } };
const rows = () => page.locator('table.listing button[formaction$="hours_delete"]').count();
const dialog = page.locator('dialog.confirmation[open]');

try {
  await page.goto(`${BASE}/admin.php`);
  await page.fill('input[name="username"]', 'admin');
  await page.fill('input[name="password"]', PASSWORD);
  await Promise.all([page.waitForNavigation(), page.press('input[name="password"]', 'Enter')]);
  await page.goto(`${BASE}/admin.php?module=business`, { waitUntil: 'networkidle' });
  check(await rows() === 2, `two exceptions to start with, found ${await rows()}`);

  // nothing typed: Delete goes through without a question
  await Promise.all([page.waitForNavigation(), page.locator('table.listing button[formaction$="hours_delete"]').first().click()]);
  check(await dialog.count() === 0, 'no question while nothing is unsaved');
  check(await rows() === 1, `the exception was deleted at once, ${await rows()} left`);

  // something typed: Delete asks, Cancel keeps the page and what was typed
  await page.fill('#company_phone', '+420 111 222 333');
  await page.locator('table.listing button[formaction$="hours_delete"]').first().click();
  await dialog.waitFor();
  check(/not saved/.test(await dialog.locator('p').innerText()), 'the question says that changes are not saved');
  await dialog.locator('[data-no]').click();
  check(await dialog.count() === 0, 'Cancel closes the question');
  check(await rows() === 1 && await page.inputValue('#company_phone') === '+420 111 222 333', 'Cancel keeps the exception and what was typed');

  // and confirmed (Delete is a dangerous button: it is held)
  await page.locator('table.listing button[formaction$="hours_delete"]').first().click();
  await dialog.waitFor();
  const yes = dialog.locator('[data-yes]');
  const box = await yes.boundingBox();
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  await Promise.all([page.waitForNavigation(), (async () => { await page.mouse.down(); await page.waitForTimeout(1200); await page.mouse.up(); })()]);
  check(await rows() === 0, 'the exception is deleted once confirmed');
} catch (e) {
  failures.push(`walk failed: ${e.message}`);
}
await browser.close();
if (failures.length) { console.error(failures.join('\n')); process.exit(1); }
console.log('ok');
