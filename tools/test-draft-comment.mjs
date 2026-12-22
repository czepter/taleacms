// Talea – quoting selected text in a comment on a shared draft (run by
// tests/Browser/BrowserWalkTest.php::testSelectedTextIsQuotedInADraftComment): text selected with the mouse shows in the comment form and is
// sent with the comment; the page has no script error. Env: LINK (a preview link that allows comments), CHROME, NODE_PATH.
import { createRequire } from 'node:module';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { LINK, CHROME } = process.env;
const failures = [];
const check = (ok, message) => { if (!ok) { failures.push(message); } };

const browser = await chromium.launch({ executablePath: CHROME, headless: true });
try {
  const page = await browser.newPage({ viewport: { width: 1200, height: 900 }, locale: 'en-GB' });
  page.setDefaultTimeout(10000);
  page.on('pageerror', (e) => failures.push(`script error: ${e.message}`));
  await page.goto(LINK);
  await page.locator('#tl-comment > .tl-comments-btn').click();

  const words = await page.getByText('Quotable').evaluate((p) => { // where the words are: the paragraph is wider than its text
    p.scrollIntoView({ block: 'center' });
    const range = document.createRange();
    range.selectNodeContents(p);
    const { left, right, top, height } = range.getBoundingClientRect();
    return { left, right, y: top + height / 2 };
  });
  await page.mouse.move(words.left + 1, words.y);
  await page.mouse.down();
  await page.mouse.move(words.right + 5, words.y, { steps: 5 });
  await page.mouse.up();
  const quote = page.locator('[data-tl-comment-quote]');
  check(await quote.isVisible(), 'the selected text should show in the comment form');
  check(await quote.locator('span').textContent() === 'Quotable', `the form shows the quote "${await quote.locator('span').textContent()}"`);
  check(await page.locator('[data-tl-comment-element]').isVisible(), 'the clicked element should be attached too');

  await page.fill('#tl-comment-panel [name="name"]', 'Zed');
  await page.fill('#tl-comment-panel [name="text"]', 'Please reword this');
  await Promise.all([page.waitForURL(/[?&]comment=ok/), page.locator('#tl-comment-panel button[type="submit"]').click()]);
} catch (e) {
  failures.push(e.message.split('\n').slice(0, 4).join(' '));
}
await browser.close();
console.log(failures.length ? 'FAIL  draft comment: quote' : 'ok    draft comment: quote');
if (failures.length) { console.error(failures.join('\n')); process.exit(1); }
