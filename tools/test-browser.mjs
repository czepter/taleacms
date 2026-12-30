// Talea – browser smoke test (run by tests/Browser/BrowserWalkTest.php): walks the admin, the visual builder,
// and the public site in Chromium and fails on any non-200 response, uncaught script error, or console error.
// Env: BASE, PASSWORD (admin), CHROME (browser binary), NODE_PATH (folder with playwright-core).
import { createRequire } from 'node:module';

const require = createRequire(`${process.env.NODE_PATH}/`);
const { chromium } = require('playwright-core');
const { BASE, PASSWORD, CHROME } = process.env;

const browser = await chromium.launch({ executablePath: CHROME, headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'en-GB' });
await context.addInitScript(() => {
  try { localStorage.setItem('tl-bd-tour', '1'); } catch { /* ignore */ }
});
const page = await context.newPage();
page.setDefaultTimeout(15000);

const errors = [];
let where = '';
let steps = 0;

page.on('pageerror', (err) => errors.push(`${where}: pageerror: ${err.message}`));
page.on('console', (msg) => {
  if (msg.type() === 'error' && !/Failed to load resource/.test(msg.text())) {
    errors.push(`${where}: console.error: ${msg.text()}`);
  }
});

const canvas = () => page.frameLocator('.bd-canvas iframe').first();
const expect = (condition, message) => { if (!condition) { throw new Error(message); } };

async function until(fn, arg, what, timeout = 15000) {
  await page.waitForFunction(fn, arg, { timeout }).catch((err) => {
    throw new Error(`timed out waiting until ${what}: ${err.message.split('\n')[0]}`);
  });
}

async function step(name, fn) {
  where = name;
  const before = errors.length;
  try {
    await fn();
  } catch (err) {
    errors.push(`${name}: ${err.message.split('\n').slice(0, 4).join(' ')}`);
  }
  steps++;
  console.log(`  ${errors.length === before ? 'ok   ' : 'FAIL '}  ${name}`);
}

async function visit(url) {
  const response = await page.goto(BASE + url, { waitUntil: 'networkidle' });
  expect(response !== null, `${url} returned no HTTP response`);
  expect(response.status() === 200, `${url} returned HTTP ${response.status()}`);
  return response;
}

async function builderIdle() {
  await until(
    () => {
      const s = window.taleaBuilder?.state;
      return !!s && !s.timer && !s.saving && !s.retries && !s.gesture
        && !document.querySelector('.bd-frame iframe.bd-loading');
    },
    null,
    'builder autosave completes and canvas settles',
  );
}

async function builderSaved() {
  await until(
    () => {
      const s = window.taleaBuilder?.state;
      return !!s && !s.timer && !s.saving && !s.retries && s.saved === JSON.stringify(s.build)
        && !document.querySelector('.bd-frame iframe.bd-loading');
    },
    null,
    'builder draft is saved on the server',
  );
}

async function switchDevice(label, bp) {
  await builderIdle();
  for (let attempt = 0; attempt < 3; attempt++) {
    if (await page.evaluate(() => window.taleaBuilder.state.bp) === bp) { break; }
    await page.getByRole('button', { name: label }).first().click();
    const ok = await page.waitForFunction((x) => window.taleaBuilder.state.bp === x, bp, { timeout: 3000 })
      .then(() => true).catch(() => false);
    if (ok) { break; }
  }
  expect(await page.evaluate(() => window.taleaBuilder.state.bp) === bp, `builder did not switch to ${label}`);
  await builderIdle();
}

// ---------- 1. Admin sign-in and module smoke walk ----------

await step('admin: sign in', async () => {
  await visit('/admin.php');
  await page.fill('input[name="username"]', 'admin');
  await page.fill('input[name="password"]', PASSWORD);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle' }),
    page.press('input[name="password"]', 'Enter'),
  ]);
  expect(await page.locator('input[name="password"]').count() === 0, 'login form is still visible after sign-in');
});

let PAGE = '';
await step('admin: find a page to edit in the builder', async () => {
  await visit('/admin.php?module=pages');
  const link = page.locator('a[href*="/admin/pages/edit/"]').first();
  await link.waitFor({ state: 'attached' });
  const href = await link.getAttribute('href');
  PAGE = new URL(href, BASE).pathname.split('/').pop() ?? '';
  expect(PAGE.length > 0, `could not read page id from ${href}`);
});

const ADMIN_MODULES = [
  '/admin.php',
  '/admin.php?module=pages',
  '/admin.php?module=news',
  '/admin.php?module=collections',
  '/admin.php?module=media',
  '/admin.php?module=appearance',
  '/admin.php?module=parts',
  '/admin.php?module=users',
  '/admin.php?module=enquiries',
  '/admin.php?module=forms',
  '/admin.php?module=bookings',
  '/admin.php?module=settings',
  '/admin.php?module=status',
];

for (const url of ADMIN_MODULES) {
  await step(`admin: open ${url}`, async () => { await visit(url); });
}

await step('admin: onboarding split-screen uses full desktop width and respects hidden containers', async () => {
  await visit('/admin.php?module=wizard');
  const stepLayout = await page.evaluate(() => {
    const shell = document.querySelector('.ob-shell');
    const card = document.querySelector('.ob-card');
    const logoActive = document.querySelector('[data-ob-logo-active]');
    return {
      shellWidth: shell ? shell.getBoundingClientRect().width : 0,
      cardWidth: card ? card.getBoundingClientRect().width : 0,
      logoActiveDisplay: logoActive ? getComputedStyle(logoActive).display : 'missing',
    };
  });
  expect(stepLayout.shellWidth >= 1000, `.ob-shell on /admin/wizard is squeezed (${stepLayout.shellWidth}px)`);
  expect(stepLayout.cardWidth >= 900, `.ob-card on /admin/wizard is squeezed (${stepLayout.cardWidth}px)`);
  expect(stepLayout.logoActiveDisplay === 'none', `hidden [data-ob-logo-active] must not be visible (display: ${stepLayout.logoActiveDisplay})`);

  await visit('/admin.php?module=wizard&action=ai');
  const aiLayout = await page.evaluate(() => {
    const shell = document.querySelector('.ob-shell');
    const card = document.querySelector('.ob-card');
    const err = document.querySelector('[data-ob-ai-error]');
    const loading = document.querySelector('[data-ob-ai-loading]');
    return {
      shellWidth: shell ? shell.getBoundingClientRect().width : 0,
      cardWidth: card ? card.getBoundingClientRect().width : 0,
      errorHidden: err ? err.hasAttribute('hidden') : false,
      errorDisplay: err ? getComputedStyle(err).display : 'missing',
      loadingHidden: loading ? loading.hasAttribute('hidden') : false,
      loadingDisplay: loading ? getComputedStyle(loading).display : 'missing',
    };
  });
  expect(aiLayout.shellWidth >= 1000, `.ob-shell on /admin/wizard/ai is squeezed (${aiLayout.shellWidth}px)`);
  expect(aiLayout.cardWidth >= 900, `.ob-card on /admin/wizard/ai is squeezed (${aiLayout.cardWidth}px)`);
  expect(aiLayout.errorHidden && aiLayout.errorDisplay === 'none', `hidden [data-ob-ai-error] must have display:none (got ${aiLayout.errorDisplay})`);
  expect(aiLayout.loadingHidden && aiLayout.loadingDisplay === 'none', `hidden [data-ob-ai-loading] must have display:none (got ${aiLayout.loadingDisplay})`);
});

// ---------- 2. Visual builder: select, inspect, edit, save draft, publish ----------

let editedPagePath = '';
const EDITED_HEADING = 'Browser smoke test heading';

await step('builder: open canvas, select heading, inspect panels and breakpoints', async () => {
  await visit(`/admin.php?module=pages&action=builder&id=${PAGE}`);
  await until(() => !!window.taleaBuilder?.previewDoc()?.querySelector('h1'), null, 'builder canvas renders an h1');
  await builderIdle();

  const pageUrl = await page.evaluate(() => JSON.parse(document.getElementById('builder-data').textContent).page.url);
  editedPagePath = new URL(pageUrl, BASE).pathname;

  const heading = canvas().locator('h1').first();
  await heading.waitFor();
  await heading.click();
  await until(() => !!window.taleaBuilder.state.selected, null, 'heading is selected');

  await page.getByRole('tab', { name: 'Style' }).first().click();
  await switchDevice('Mobile', 'mobile');
  await switchDevice('Desktop', 'base');

  await page.locator('.bd-rail button[aria-label="Add elements and sections"]').click();
  await page.locator('.bd-elements button, .bd-library button').first().waitFor();
  await page.locator('.bd-rail button[aria-label="Structure"]').click();
  await page.locator('.bd-tree').waitFor();
});

await step('builder: edit heading, save draft, and publish cleanly', async () => {
  await canvas().locator('h1').first().click();
  await until(() => !!window.taleaBuilder.state.selected, null, 'heading is selected for editing');

  await page.getByRole('tab', { name: 'Content' }).first().click();
  const field = page.locator('.bd-panel textarea, .bd-panel input[type="text"]').first();
  await field.waitFor();
  await field.fill(EDITED_HEADING);

  await builderSaved();
  await until(
    (expected) => (window.taleaBuilder.previewDoc()?.querySelector('h1')?.textContent ?? '').includes(expected),
    EDITED_HEADING,
    'canvas displays the edited heading',
  );

  const publishBtn = page.getByRole('button', { name: /^Publish$/ }).first();
  await publishBtn.waitFor();
  await publishBtn.click();

  const publishAnyway = page.locator('dialog.bd-dialog[open] button', { hasText: /Publish anyway/ }).first();
  const outcome = await Promise.race([
    publishAnyway.waitFor({ state: 'visible' }).then(() => 'dialog'),
    until(() => /^Published/.test(document.querySelector('.bd-status')?.textContent ?? ''), null, 'publish status')
      .then(() => 'published'),
  ]);
  if (outcome === 'dialog') {
    await publishAnyway.click();
    await until(() => /^Published/.test(document.querySelector('.bd-status')?.textContent ?? ''), null, 'publish status');
  }
  await builderIdle();
  expect(await page.evaluate(() => !window.taleaBuilder.state.changed), 'builder still reports unsaved changes');

  await visit(editedPagePath);
  await page.locator('h1', { hasText: EDITED_HEADING }).first().waitFor();
});

// ---------- 3. Public site pages, gallery viewer, and booking date picker ----------

for (const url of ['/', '/news', '/contact']) {
  await step(`public: open ${url}`, async () => { await visit(url); });
}

await step('public: mobile navigation menu toggle', async () => {
  await page.setViewportSize({ width: 390, height: 844 });
  try {
    await visit('/');
    const accept = page.getByRole('button', { name: /Accept|Allow/ }).first();
    if (await accept.isVisible()) { await accept.click(); }
    const toggle = page.locator('.tl-nav-switch, button[popovertarget]').first();
    if (await toggle.isVisible()) { await toggle.click(); }
  } finally {
    await page.setViewportSize({ width: 1440, height: 900 });
  }
});

await step('public: gallery slideshow and fullscreen lightbox', async () => {
  await visit('/gallery-test');
  const accept = page.getByRole('button', { name: /Accept|Allow/ }).first();
  if (await accept.isVisible()) { await accept.click(); }

  const missingA11y = await page.evaluate(() => (
    [...document.querySelectorAll('.tl-gallery img')].filter((img) => !img.getAttribute('alt')).length
    + [...document.querySelectorAll('.tl-gallery')].filter((g) => !g.getAttribute('aria-label')).length
  ));
  expect(missingA11y === 0, `${missingA11y} gallery images lack alt text or galleries lack aria-label`);

  const nextSlide = page.locator('.tl-gallery--slideshow[data-enabled] .tl-slider-arrows [data-step="1"]');
  await nextSlide.waitFor();
  await nextSlide.click();
  await until(
    () => (document.querySelector('.tl-gallery-strip')?.scrollLeft ?? 0) >= 10,
    null,
    'slideshow strip scrolls after clicking next arrow',
  );

  const photo = page.locator('.tl-gallery--fullscreen img').nth(1);
  await photo.waitFor();
  await photo.focus();
  await page.keyboard.press('Enter');

  const dialog = page.locator('dialog.tl-lightbox[open]');
  await dialog.waitFor();
  const caption = dialog.locator('p');
  expect((await caption.innerText()).startsWith('2 / 4'), `lightbox opened on wrong photo: ${await caption.innerText()}`);

  await page.keyboard.press('ArrowRight');
  await until(
    () => (document.querySelector('dialog.tl-lightbox[open] p')?.innerText ?? '').startsWith('3 / 4'),
    null,
    'lightbox advances to photo 3 / 4',
  );

  await page.keyboard.press('Escape');
  await dialog.waitFor({ state: 'detached' });
  const focusedAlt = await page.evaluate(() => {
    const active = document.activeElement;
    return active?.tagName === 'IMG' && active.closest('.tl-gallery--fullscreen') ? active.getAttribute('alt') : null;
  });
  expect(focusedAlt === 'Photo gt-b', `focus did not return to triggering photo: ${focusedAlt}`);
});

await step('public: booking date picker loads days and time slots', async () => {
  await visit('/booking-test');
  expect(await page.locator('.tl-booking [data-no-script]:visible').count() === 0, 'no-script fallback should be hidden');

  await page.locator('.tl-booking-days').waitFor();
  const freeDays = page.locator('.tl-booking-days button:not(:disabled)');
  if (await freeDays.count() === 0) {
    const nextMonth = page.getByRole('button', { name: 'Next month' });
    await nextMonth.waitFor();
    await nextMonth.click();
  }

  const firstFreeDay = freeDays.first();
  await firstFreeDay.waitFor();
  await firstFreeDay.click();

  const firstSlot = page.locator('.tl-booking-times button').first();
  await firstSlot.waitFor();
  expect(await page.locator('.tl-booking-days button[aria-pressed="true"]').count() === 1, 'selected day is not marked');

  await firstSlot.click();
  const chosen = page.locator('[data-selected]');
  await chosen.waitFor({ state: 'visible' });
  expect((await chosen.innerText()).trim().length > 0, 'chosen time summary is empty');
});

await browser.close();
if (errors.length) {
  console.log(`\nSCRIPT ERRORS: ${errors.length}\n  ` + [...new Set(errors)].join('\n  '));
  process.exit(1);
}
console.log(`\nBROWSER TEST OK (${steps} steps)`);
