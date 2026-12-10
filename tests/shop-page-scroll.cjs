/* Disposable WordPress seeded by shop-page-scroll-seed.php. No checkout. */
const assert = require('node:assert/strict');
const { webkit, devices } = require('playwright');
const base = new URL(process.env.RPS_BASE || 'http://127.0.0.1:8086');
assert.equal(base.hostname, '127.0.0.1', 'Loopback fixture only');

(async () => {
  const browser = await webkit.launch({ executablePath: process.env.RPS_WEBKIT || undefined });
  try {
    for (const config of [
      { viewport: { width: 1440, height: 800 } },
      devices['iPhone 13'],
    ]) {
      const page = await browser.newPage(config);
      await page.route('**/*', route =>
        new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
      await page.goto(new URL('/shop-scroll-fixture/', base).href);
      const shop = page.locator('.ssshop-catalogue');
      const cards = shop.locator('.ssshop-card');
      assert.equal(await cards.count(), 14);
      const dimensions = await shop.evaluate(el => ({
        fit: el.dataset.rpsFit,
        overflowY: getComputedStyle(el).overflowY,
        maxBlockSize: getComputedStyle(el).maxBlockSize,
        tabindex: el.getAttribute('tabindex'),
        height: el.clientHeight,
        scrollHeight: el.scrollHeight,
        viewportHeight: innerHeight,
      }));
      console.log(config.viewport.width, dimensions);
      assert.equal(dimensions.fit, 'false');
      assert.equal(dimensions.overflowY, 'visible');
      assert.equal(dimensions.maxBlockSize, 'none');
      assert.equal(dimensions.tabindex, null);
      assert.ok(dimensions.height > dimensions.viewportHeight, 'Catalogue grows past the viewport');
      await cards.last().scrollIntoViewIfNeeded();
      assert.ok(await page.evaluate(() => window.scrollY > 0), 'The page scrolls to the last item');
      assert.equal(await shop.evaluate(el => el.scrollTop), 0);
      assert.ok(await shop.locator('.ssshop-cart-summary').isVisible());
      await cards.last().locator('.ssshop-personalise').click();
      const dialog = page.getByRole('dialog');
      await dialog.waitFor();
      await dialog.getByRole('button', { name: 'Close personalisation' }).click();
      await dialog.waitFor({ state: 'hidden' });

      await page.goto(new URL('/adopt/', base).href);
      assert.equal(await page.locator('#asm-adoptables-widget').getAttribute('data-rps-fit'), 'true',
        'Other widgets keep the suite setting');
      await page.close();
    }
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
