/* Disposable WordPress only; checks the actual Adoptables card colour. */
const assert = require('node:assert/strict');
const { webkit, devices } = require('playwright');
const hexToRgb = hex => `rgb(${hex.slice(1).match(/../g).map(c => parseInt(c,16)).join(', ')})`;
const base = new URL(process.env.RPS_BASE || 'http://127.0.0.1:8086');
assert.equal(base.hostname, '127.0.0.1', 'Loopback fixture only');

function contrastWithWhite(rgb) {
  const [r,g,b] = rgb.match(/[\d.]+/g).map(Number).map(value => {
    const c = value / 255;
    return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  });
  return 1.05 / (0.2126*r + 0.7152*g + 0.0722*b + 0.05);
}

(async () => {
  const browser = await webkit.launch({ executablePath: process.env.RPS_WEBKIT || undefined });
  try {
    for (const device of [{ viewport:{ width:1440,height:800 } }, devices['iPhone 13']]) {
      const ctx = await browser.newContext(device);
      await ctx.route('**/*', route => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
      const page = await ctx.newPage();
      await page.goto(new URL('/adopt/', base).href);
      const widget = page.locator('#asm-adoptables-widget');
      // A common page-builder heading rule must not override the saved widget setting.
      await page.addStyleTag({ content: '.site-main h3, .entry-content h3 { color: #334155 !important; }' });
      const card = widget.locator('.rps-animal-card').first();
      await card.waitFor();
      const result = await card.evaluate(el => {
        const selectors = ['.rps-card-name','.rps-card-meta','.rps-card-breed'];
        if (getComputedStyle(el.querySelector('.rps-card-excerpt')).display !== 'none') selectors.push('.rps-card-excerpt');
        const muted = selectors.splice(1,2).map(selector => getComputedStyle(el.querySelector(selector)).color);
        return {
          muted,
          stored: getComputedStyle(el).getPropertyValue('--asm-brand').trim(),
          text: selectors.map(selector => getComputedStyle(el.querySelector(selector)).color),
        };
      });
      console.log(device.viewport.width, result);
      assert.equal(result.stored, process.env.CARD_EXPECTED_SETTING || '#401268', 'The saved widget colour was rendered');
      if (process.env.CARD_LIGHT_BRAND !== '1') {
        assert.deepEqual(result.text, result.text.map(() => hexToRgb(result.stored)));
      } else {
        assert.ok(result.text.every(value => contrastWithWhite(value) >= 4.5), 'Readable at normal card text size');
        assert.ok(result.text.every(value => {
          const [red, green, blue] = value.match(/\d+/g).map(Number);
          return red > green && green > blue;
        }), 'Light yellow is darkened without losing its hue');
      }
      const muted = hexToRgb(process.env.CARD_EXPECTED_MUTED || '#475569');
      assert.deepEqual(result.muted, [muted, muted], 'Age/sex and breed follow the saved muted option');
      if (process.env.CARD_EXPECTED_ADOPTED_MUTED) {
        await page.goto(new URL('/happy-tails/', base).href);
        const adopted = page.locator('#asm-successstories-widget .rps-animal-card').first();
        await adopted.waitFor();
        const secondary = await adopted.evaluate(el => ['.rps-card-meta','.rps-card-breed'].map(selector =>
          getComputedStyle(el.querySelector(selector)).color));
        const expected = hexToRgb(process.env.CARD_EXPECTED_ADOPTED_MUTED);
        assert.deepEqual(secondary, [expected,expected], 'Adopted age/sex and breed use its effective muted option');
        console.log(device.viewport.width, { adopted:secondary });
      }
      await ctx.close();
    }
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
