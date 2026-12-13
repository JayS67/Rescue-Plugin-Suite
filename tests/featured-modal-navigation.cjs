/* Real shortcode and gallery on a disposable WP fixture; no live records.
 * Seed with tests/rps-ci-seed.php. Override local browser binaries as needed.
 */
const assert = require('node:assert/strict');
const { chromium, webkit, devices } = require('playwright');
const base = process.env.RPS_BASE || 'http://127.0.0.1:8086';
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base)) throw new Error('Loopback fixture only');
(async () => {
  for (const [name, engine, path, device] of [
    ['Chromium', chromium, process.env.RPS_CHROMIUM, devices['Pixel 7']],
    ['WebKit', webkit, process.env.RPS_WEBKIT, devices['iPhone 13']],
  ].filter(([name]) => !process.env.RPS_ENGINE || process.env.RPS_ENGINE === name)) {
    const browser = await engine.launch({ executablePath: path || undefined });
    try {
      const page = await browser.newPage(device);
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', route => new URL(route.request().url()).origin === base
        ? route.continue() : route.abort());
      await page.goto(base + '/featured/');
      const featured = page.locator('.asm-featured-animal-widget');
      const current = featured.locator('[data-featured-page]');
      const next = featured.getByRole('button', { name: 'Next animal', exact: true });
      const prev = featured.getByRole('button', { name: 'Previous animal', exact: true });
      await featured.locator('.rps-featured-card').first().waitFor({timeout: 5000}).catch(async error => {
        console.error(await featured.innerText(), errors); throw error;
      });
      await current.filter({ hasText: /^1 of 3$/ }).waitFor({timeout: 5000}).catch(async error => {
        console.error(await featured.innerText(), await featured.evaluate(el => [innerWidth,el.clientWidth,el.querySelector('.rps-featured-track').scrollWidth]),errors);
        throw error;
      });
      assert.deepEqual(await featured.locator('.rps-featured-link').allTextContents(), ['Meet Mittens', 'Meet Cat 43', 'Meet Cat 44']);
      assert.equal(await prev.isEnabled(), false);
      await next.tap();
      await current.filter({ hasText: /^2 of 3$/ }).waitFor();
      await next.tap();
      await current.filter({ hasText: /^3 of 3$/ }).waitFor();
      assert.equal(await next.isEnabled(), false);
      await prev.tap();
      await current.filter({ hasText: /^2 of 3$/ }).waitFor();
      const link = featured.getByRole('link', { name: 'Meet Cat 43', exact: true });
      assert.equal(new URL(await link.getAttribute('href'), base).pathname, '/adopt/cat-43-f43/');
      await link.tap();
      await page.waitForURL(url => url.pathname === '/adopt/cat-43-f43/');
      const dialog = page.locator('#asm-modal');
      await dialog.waitFor({ state: 'visible' });
      assert.equal(await dialog.locator('#asm-modal-name').textContent(), 'Cat 43');
      await dialog.getByRole('button', { name: 'Close', exact: true }).tap();
      await dialog.waitFor({ state: 'hidden' });
      assert.equal(page.url(), base + '/adopt/');
      assert.deepEqual(errors, []);
      console.log('PASS ' + name + ' touch: exact one-animal steps, canonical link retained, matching Adoptables modal opens and closes to listing.');
    } finally {
      await browser.close();
    }
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
