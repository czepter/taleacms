// Talea – the answer to a sent form is in view under a sticky site header of two rows, and a refusal takes the focus (run by
// tests/Browser/BrowserWalkTest.php::testTheAnswerOfASentFormIsInView). The pages put the form far below a long text; each answer address is
// opened as the redirect after a send leads there, then reloaded. Measured: the answer's top against the header's bottom, its bottom against
// the window, and elementFromPoint in its first and last line of text. The table reservation answers in the page: its answer is measured
// after the press.
// Env: BASE, CHROME, NODE_PATH, ANSWERS (JSON: the answer addresses, made by the PHP test), PHASE ('sticky' or 'static': the header without
// sticky), MEASURES (optional: print every measurement).
import { createRequire } from 'node:module';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { BASE, CHROME, ANSWERS, PHASE, MEASURES } = process.env;
const answers = JSON.parse(ANSWERS);
const failures = [];
const browser = await chromium.launch({ executablePath: CHROME, headless: true });
const SIZES = [{ width: 1440, height: 900 }, { width: 390, height: 844 }];

// where the answer is: the header's bottom (what stays at the top of the window), the answer's box, and whether a point in its first and last
// line of text hits it (nothing lies over it)
const measure = (page, selector) => page.evaluate((sel) => {
  const el = document.querySelector(sel);
  if (!el) { return null; }
  let header = 0;
  document.querySelectorAll('body > *:not(main) , body > * > header').forEach((h) => {
    const style = getComputedStyle(h);
    if (style.position !== 'sticky' && style.position !== 'fixed') { return; }
    const box = h.getBoundingClientRect();
    if (box.top <= 1 && box.bottom > header) { header = box.bottom; }
  });
  const box = el.getBoundingClientRect();
  const range = document.createRange();
  range.selectNodeContents(el);
  const lines = Array.from(range.getClientRects()).filter((r) => r.width > 0 && r.height > 0);
  const hits = (r, x) => { const at = document.elementFromPoint(x, r.top + r.height / 2); return !!at && (at === el || el.contains(at)); };
  return {
    top: Math.round(box.top), bottom: Math.round(box.bottom), header: Math.round(header), window: innerHeight, scroll: Math.round(scrollY),
    first: lines.length ? hits(lines[0], lines[0].left + 2) : false, last: lines.length ? hits(lines[lines.length - 1], lines[lines.length - 1].right - 2) : false,
    focused: document.activeElement === el, active: document.activeElement ? document.activeElement.tagName : '',
  };
}, selector);

function judge(name, m, { focus }) {
  if (MEASURES) { console.log(`${name}: ${JSON.stringify(m)}`); }
  if (!m) { failures.push(`${name}: no answer on the page`); return; }
  const problems = [];
  if (m.top < m.header) { problems.push(`top ${m.top} above the header's bottom ${m.header}`); }
  if (m.bottom > m.window) { problems.push(`bottom ${m.bottom} below the window ${m.window}`); }
  if (!m.first || !m.last) { problems.push(`covered (first line ${m.first}, last line ${m.last})`); }
  if (focus && !m.focused) { problems.push(`the focus is on ${m.active}`); }
  if (problems.length) { failures.push(`${name}: ${problems.join('; ')} ${JSON.stringify(m)}`); }
}

async function page(size, javaScript = true) {
  const context = await browser.newContext({ viewport: size, locale: 'en-GB', javaScriptEnabled: javaScript });
  const p = await context.newPage();
  p.setDefaultTimeout(15000);
  p.on('pageerror', (e) => failures.push(`script error: ${e.message}`));
  return [context, p];
}

if (PHASE === 'sticky') {
  for (const size of SIZES) {
    const [context, p] = await page(size);
    for (const a of answers) {
      const name = `${size.width}: ${a.name}`;
      await p.goto(`${BASE}${a.url}`);
      await p.waitForLoadState('load');
      await p.waitForTimeout(300);
      judge(`${name}, after the send`, await measure(p, a.selector), { focus: a.refused });
      await p.reload();
      await p.waitForLoadState('load');
      await p.waitForTimeout(300);
      judge(`${name}, reloaded`, await measure(p, a.selector), { focus: a.refused });
    }
    // the table reservation answers in the page (fetch): a send the bot protection refuses and one that goes
    for (const refuse of [true, false]) {
      const name = `${size.width}: reservation, ${refuse ? 'refused' : 'sent'}`;
      await p.goto(`${BASE}/answer-reserve`);
      await p.waitForLoadState('load');
      const f = p.locator('form[data-reservation]');
      await f.locator('.tl-reservation-chip:has(input[name="day"]:not([disabled]):not([value="other"]))').nth(1).click();
      await f.locator('.tl-reservation-chip:has(input[name="time"]:not([disabled]))').first().click();
      await f.locator('input[name="name"]').fill('Table Answer');
      await f.locator('input[name="email"]').fill(`table-${size.width}-${refuse ? 'no' : 'yes'}@example.org`);
      // the bot protection's least time from the page (data-wait) has passed, so the signature is what is checked
      await p.waitForTimeout(Number(await f.locator('input[name="as_time"]').getAttribute('data-wait')) * 1000 + 300);
      if (refuse) { await f.evaluate((form) => { form.elements.as_time.value = '1'; }); }
      await f.locator('button[type=submit][data-book]').click();
      const selector = refuse ? '.tl-reservation > .tl-reservation-error' : '.tl-reservation-done';
      try { await p.locator(selector).waitFor({ timeout: 15000 }); } catch (e) {
        failures.push(`${name}: no answer (${await p.evaluate(() => Array.from(document.querySelectorAll('.tl-reservation-error, .tl-reservation-message')).map((n) => n.textContent.trim()).filter(Boolean).join(' | '))})`);
        continue;
      }
      await p.waitForTimeout(800);
      judge(name, await measure(p, selector), { focus: true });
    }
    // an ordinary visit moves no focus
    await p.goto(`${BASE}/answer-form`);
    await p.waitForLoadState('load');
    await p.waitForTimeout(300);
    const active = await p.evaluate(() => document.activeElement && document.activeElement.tagName);
    if (active !== 'BODY') { failures.push(`${size.width}: an ordinary visit moved the focus to ${active}`); }
    await context.close();
    // without a script: only reported (MEASURES), the answer stays where the browser's jump puts it
    const [plain, q] = await page(size, false);
    const refused = answers.find((a) => a.name === 'contact form, refused');
    await q.goto(`${BASE}${refused.url}`);
    await q.waitForTimeout(300);
    if (MEASURES) { console.log(`${size.width}: contact form, refused, without a script: ${JSON.stringify(await q.evaluate(() => { const el = document.querySelector('.tl-form-error'); const h = document.querySelector('header'); return el && { top: Math.round(el.getBoundingClientRect().top), header: Math.round(h.getBoundingClientRect().bottom) }; }))}`); }
    await plain.close();
  }
} else {
  // the header is not sticky: a refusal is still in view, and an ordinary anchor link to a heading leaves no large gap above it
  for (const size of SIZES) {
    const [context, p] = await page(size);
    const refused = answers.find((a) => a.name === 'contact form, refused');
    await p.goto(`${BASE}${refused.url}`);
    await p.waitForLoadState('load');
    await p.waitForTimeout(300);
    judge(`${size.width}: without a sticky header, ${refused.name}`, await measure(p, refused.selector), { focus: true });
    await p.goto(`${BASE}/answer-form#topic`);
    await p.waitForLoadState('load');
    await p.waitForTimeout(300);
    const top = await p.evaluate(() => Math.round(document.getElementById('topic').getBoundingClientRect().top));
    if (MEASURES) { console.log(`${size.width}: heading #topic without a sticky header: ${top}`); }
    if (top < 0 || top > 200) { failures.push(`${size.width}: an anchor link to a heading puts it at ${top} px`); }
    await context.close();
  }
}

await browser.close();
if (failures.length) {
  console.error(failures.join('\n'));
  process.exit(1);
}
console.log(`${PHASE}: all answers in view`);
