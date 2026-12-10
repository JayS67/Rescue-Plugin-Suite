/* Run against the disposable WordPress gallery fixture with the four Adopted boxes checked. */
const assert = require('node:assert/strict');
const { webkit, devices } = require('playwright');
const base = process.env.RPS_BASE || 'http://127.0.0.1:8086';
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base)) throw new Error('Loopback fixture only');
(async () => {
  const browser = await webkit.launch({executablePath: process.env.RPS_WEBKIT || undefined});
  try {
    for (const config of [devices['iPhone 13'], { viewport:{width:1280,height:850} }]) {
      const page = await browser.newPage(config);
      await page.route('**/*', r => new URL(r.request().url()).origin === base ? r.continue() : r.abort());
      await page.goto(base+'/happy-tails/');
      const gallery = page.locator('#asm-successstories-widget');
      assert.equal(await gallery.getAttribute('data-rps-hide-header'), 'true');
      assert.equal(await gallery.getAttribute('data-rps-transparent'), 'true');
      const header = await gallery.locator('.rps-widget-heading').evaluate(el=>getComputedStyle(el).backgroundColor);
      assert.equal(header, 'rgba(0, 0, 0, 0)');
      assert.equal(await gallery.evaluate(el=>getComputedStyle(el).backgroundColor), 'rgba(0, 0, 0, 0)');
      assert.equal(await gallery.locator('.rps-widget-subtitle').isVisible(), false);
      assert.equal(await gallery.locator('.rps-widget-footer').isVisible(), false);
      assert.equal(await gallery.getByRole('combobox',{name:'Adoption stories year'}).isVisible(), true);
      const modalLink=gallery.locator('#asm-plugin-grid a[data-animalid="42"]');
      await modalLink.waitFor();
      await modalLink.click();
      const story = page.getByRole('dialog');
      await story.waitFor();
      assert.equal(await story.getAttribute('data-rps-transparent'), null);
      await story.getByRole('button',{name:'Close',exact:true}).click();
      await story.waitFor({state:'hidden'});
      await page.goto(base+'/adopt/');
      const other = page.locator('#asm-adoptables-widget');
      assert.equal(await other.getAttribute('data-rps-hide-header'), 'false');
      assert.equal(await other.getAttribute('data-rps-transparent'), 'false');
      console.log('PASS '+ page.viewportSize().width +'px: Adopted decoration hidden, year and modal usable, Adoptables unaffected.');
      await page.close();
    }
  } finally {
    await browser.close();
  }
})().catch(e=>{console.error(e); process.exitCode=1;});
