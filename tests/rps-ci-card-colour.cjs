const assert = require('node:assert/strict');
const {chromium, webkit} = require('playwright');
const base = 'http://127.0.0.1:8086';

async function test(engine) {
  const browser = await engine.launch();
  try {
    const admin = await browser.newPage();
    const visitor = await browser.newPage();
    for (const page of [admin, visitor]) {
      await page.route('**/*', route => route.request().url().startsWith(base + '/') ? route.continue() : route.abort());
    }
    await admin.goto(base + '/wp-login.php');
    await admin.fill('#user_login', 'fixtureadmin');
    await admin.fill('#user_pass', 'fixture-only-password');
    await Promise.all([admin.waitForNavigation(), admin.click('#wp-submit')]);
    const settings = base + '/wp-admin/admin.php?page=plugin-ui-suite&tab=global';
    await admin.goto(settings);
    const group = admin.locator('[data-rps-card-colour]');
    const picker = group.locator('input[type=color]');
    const toggle = group.locator('input[type=checkbox]');
    const initial = await picker.inputValue();
    assert.equal(await toggle.isChecked(), false);
    async function background() {
      await visitor.goto(base + '/adopt/');
      return visitor.locator('.rps-animal-card').first().evaluate(el => getComputedStyle(el).backgroundColor);
    }
    const original = await background();
    async function save(hex, enabled) {
      await picker.evaluate((el, value) => {
        el.value = value;
        for (const event of ['input','change']) el.dispatchEvent(new Event(event, {bubbles:true}));
      }, hex);
      assert.equal(await toggle.isChecked(), true);
      assert.equal(await group.locator('code').textContent(), hex);
      if (!enabled) await toggle.evaluate(el => el.click());
      await Promise.all([admin.waitForNavigation(), picker.evaluate(el => el.form.requestSubmit())]);
      await admin.goto(settings);
      assert.equal(await picker.inputValue(), hex);
      assert.equal(await toggle.isChecked(), enabled);
    }
    await save('#bfe2fc', true);
    assert.equal(await background(), 'rgb(191, 226, 252)');
    await save('#f5d3e2', true);
    assert.equal(await background(), 'rgb(245, 211, 226)');
    await save(initial, false);
    assert.equal(await background(), original);
    console.log(engine.name(), 'card colour changes and default restored');
  } finally {
    await browser.close();
  }
}
test(chromium).then(() => test(webkit)).catch(error => { console.error(error); process.exitCode = 1; });
