/* Disposable WordPress only. Resize while scrolling in WebKit, with local test photos. */
const assert = require('node:assert/strict');
const { webkit, devices } = require('playwright');
const base = new URL(process.env.RPS_BASE || 'http://127.0.0.1:8086');
assert.equal(base.hostname, '127.0.0.1', 'Loopback fixture only');
const picture = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><rect width="64" height="64" fill="#401268"/></svg>';

(async () => {
  const browser = await webkit.launch({ executablePath: process.env.RPS_WEBKIT || undefined });
  try {
    for (const [path, grid, previous, next, isAdoptables] of [
      ['/adopt/', '#asm-grid', '#asm-prev-bottom', '#asm-next-bottom', true],
      ['/happy-tails/', '#asm-plugin-grid', '#asm-plugin-prev-bottom', '#asm-plugin-next-bottom', false],
    ]) {
      if (process.env.RPS_GALLERY && process.env.RPS_GALLERY !== path) continue;
      const page = await browser.newPage(devices['iPhone 13']);
      await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== base.origin) return route.abort();
        if (url.href.includes('animal-image')) return route.fulfill({contentType:'image/svg+xml',body:picture});
        return route.continue();
      });
      await page.goto(new URL(path,base).href);
      await page.locator(grid+'[aria-busy=false]').waitFor();
      const first = page.locator(grid+' .rps-animal-card img').first();
      await first.waitFor();
      await page.waitForFunction(css => document.querySelector(css+' .rps-animal-card img')?.naturalWidth > 0, grid);
      const original = await first.elementHandle();
      const originalSrc = await first.evaluate(el=>el.src);
      const originalColumns = await page.locator(grid).evaluate(e => getComputedStyle(e).gridTemplateColumns.split(' ').length);
      // These heights traverse the same viewport-resize route used when the
      // phone browser chrome changes. The first card is still on page one.
      for (const [height, y] of [[780,400],[832,0],[760,500],[844,0]]) {
      if (process.env.RPS_GALLERY && process.env.RPS_GALLERY !== path) continue;
        await page.setViewportSize({width:390,height});
        await page.evaluate(top => window.scrollTo(0, top), y);
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        assert.equal(await first.evaluate(el=>el.src),originalSrc, path+' same animal');
        assert.equal(await original.evaluate(el=>el.isConnected && el.naturalWidth > 0),true,path+' preserved decoded photo');
        assert.equal(await first.evaluate((el,was)=>el===was,original),true,path+' preserved image node');
      }
      if (isAdoptables) {
        const fav = page.locator(grid+' .asm-fav-toggle').first();
        await fav.scrollIntoViewIfNeeded();
        const before = await fav.getAttribute('aria-pressed');
        await fav.evaluate(element=>element.click());
        assert.equal(await fav.getAttribute('aria-pressed'),before==='true'?'false':'true','Favourite toggles exactly once after resizes');
      }
      const controls = page.locator(next);
      assert.equal(await controls.isEnabled(),true,path+' multiple pages');
      await controls.evaluate(element=>element.click());
      assert.notEqual(await first.evaluate(el=>el.src),originalSrc,path+' next page changes animal');
      await page.locator(previous).evaluate(element=>element.click());
      assert.equal(await first.evaluate(el=>el.src),originalSrc,path+' previous page restores animal');

      await page.setViewportSize({width:260,height:800});
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      const newColumns = await page.locator(grid).evaluate(e => getComputedStyle(e).gridTemplateColumns.split(' ').length);
      assert.ok(newColumns < originalColumns, path+' responsive columns still change on real width change');
      console.log('PASS', path, 'decoded photo retained during height/scroll changes; paging and responsive columns work.');
      await page.close();
    }
  } finally {await browser.close();}
})().catch(error => {console.error(error);process.exitCode=1;});
