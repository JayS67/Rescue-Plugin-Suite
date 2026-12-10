// Disposable WordPress only. Requires an admin fixture, [rescue_shop] with a
// published e-card, and a [rescue_shop_basket] page. No checkout is started.
const assert = require('node:assert/strict');
const { webkit } = require('playwright');

(async () => {
  const base = new URL(process.env.SHOP_TEST_BASE || 'http://127.0.0.1:8086');
  assert.equal(base.hostname, '127.0.0.1', 'Only run against a loopback WordPress fixture');
  const browser = await webkit.launch({ executablePath: process.env.WEBKIT_PATH, headless: true });
  const admin = await browser.newContext();
  const visitor = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
  for (const context of [admin, visitor]) {
    await context.route('**/*', route => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
  }
  const edit = await admin.newPage();
  const shop = await visitor.newPage();
  const settings = new URL('/wp-admin/admin.php?page=plugin-ui-suite&tab=shop&shop_section=settings&shop_tab=shop', base);
  const storefront = new URL(process.env.SHOP_TEST_STOREFRONT || '/?page_id=2', base);
  const basket = new URL(process.env.SHOP_TEST_BASKET || '/?page_id=3', base);
  const locate = name => edit.getByLabel(name, { exact: true });
  const vars = el => el.evaluate(e => [getComputedStyle(e).backgroundColor, getComputedStyle(e).color]);
  try {
    assert.equal((await edit.goto(new URL('/wp-login.php', base).href)).status(), 200);
    await edit.locator('#user_login').fill(process.env.SHOP_TEST_USER || 'fixtureadmin');
    await edit.locator('#user_pass').fill(process.env.SHOP_TEST_PASSWORD || 'fixture-only-password');
    const [login] = await Promise.all([
      edit.waitForResponse(r => new URL(r.url()).pathname === '/wp-login.php' && r.request().method() === 'POST'),
      edit.locator('#wp-submit').click()
    ]);
    assert.equal(login.status(), 302, 'Fixture administrator signed in');
    await edit.waitForURL(url => url.pathname.startsWith('/wp-admin/'));
    assert.equal((await edit.goto(settings.href)).status(), 200);
    const original = {
      header: await locate('Hide header').isChecked(),
      hideTitle: await locate('Hide title').isChecked(),
      transparent: await locate('Transparent background').isChecked(),
      label: await locate('Small label above title').inputValue(),
      title: await locate('Shop title').inputValue(),
      subheading: await locate('Shop subheading').inputValue(),
      mode: await locate('Shop background').inputValue(),
      background: await locate('Custom background colour').inputValue(),
      button: await locate('Primary button colour').inputValue()
    };
    const save = async ({ header, hideTitle, transparent, label, title, subheading, mode, background, button }) => {
      await locate('Hide header').setChecked(header);
      await locate('Hide title').setChecked(hideTitle);
      await locate('Transparent background').setChecked(transparent);
      await locate('Small label above title').fill(label);
      await locate('Shop title').fill(title);
      await locate('Shop subheading').fill(subheading);
      await locate('Shop background').selectOption(mode);
      await locate('Custom background colour').fill(background);
      await locate('Primary button colour').fill(button);
      const [saved] = await Promise.all([
        edit.waitForResponse(response => new URL(response.url()).pathname.endsWith('/wp-admin/options.php') && response.request().method() === 'POST'),
        edit.getByRole('button', { name: 'Save shop settings' }).click()
      ]);
      assert.equal(saved.status(), 302, 'WordPress accepted the submitted setting fields');
      await edit.waitForURL(url => url.searchParams.has('settings-updated') && url.pathname.endsWith('/admin.php'));
      assert.equal((await edit.goto(settings.href)).status(), 200);
      for (const [name, value] of [['Hide header', header], ['Hide title', hideTitle], ['Transparent background', transparent]]) {
        assert.equal(await locate(name).isChecked(), value, name);
      }
      for (const [name, value] of [
        ['Small label above title', label], ['Shop title', title], ['Shop subheading', subheading],
        ['Shop background', mode], ['Custom background colour', background], ['Primary button colour', button]
      ]) assert.equal(await locate(name).inputValue(), value, name);
    };
    try {
      if (process.env.SHOP_TEST_LEGACY_APPEARANCE === '1') {
        assert.equal(original.header, true, 'Legacy hidden header reads back as checked');
        assert.equal(original.transparent, true, 'Legacy transparent mode reads back as checked');
        assert.equal((await shop.goto(storefront.href)).status(), 200);
        assert.equal(await shop.locator('header.ssshop-header').count(), 0);
        assert.equal(await shop.locator('.ssshop-catalogue').getAttribute('data-ssshop-surface'), 'transparent');
        assert.equal(await shop.locator('.ssshop-cart-summary').isVisible(), true);
      }
      const design = { header:false, hideTitle:false, transparent:false, label:'A little gift', title:'Fictional gift shop', subheading:'Made for the rescue.', mode:'custom', background:'#401268', button:'#febc0f' };
      await save(design);
      assert.equal((await shop.goto(storefront.href)).status(), 200);
      const widget = shop.locator('.ssshop-catalogue');
      assert.equal(await widget.getAttribute('data-ssshop-surface'), 'custom');
      assert.deepEqual(await vars(widget), ['rgb(64, 18, 104)', 'rgb(255, 255, 255)']);
      assert.equal(await widget.getByRole('heading', { name:'Fictional gift shop' }).count(), 1);
      assert.equal(await widget.getByText('A little gift', { exact:true }).count(), 1);
      assert.equal(await widget.getByText('Made for the rescue.', { exact:true }).count(), 1);
      const open = widget.locator('.ssshop-personalise').filter({ visible:true }).first();
      assert.deepEqual(await vars(open), ['rgb(254, 188, 15)', 'rgb(0, 0, 0)']);
      const host = shop.locator('#shop-host-control');
      assert.notEqual((await vars(host))[0], 'rgb(254, 188, 15)');
      await open.click();
      const dialog = shop.getByRole('dialog');
      await dialog.waitFor();
      assert.equal(await dialog.evaluate(e => e.parentElement === document.body), true);
      assert.deepEqual(await vars(dialog.locator('.ssshop-add')), ['rgb(254, 188, 15)', 'rgb(0, 0, 0)']);
      await dialog.getByRole('button', { name:'Close personalisation' }).click();
      await dialog.waitFor({ state:'hidden' });

      await save({ ...design, hideTitle:true, transparent:true });
      await shop.reload();
      assert.equal(await widget.getByRole('heading', { name:'Fictional gift shop' }).count(), 0);
      assert.equal(await widget.getByText('A little gift', { exact:true }).count(), 1);
      assert.equal(await widget.getByText('Made for the rescue.', { exact:true }).count(), 1);
      assert.equal((await vars(widget))[0], 'rgba(0, 0, 0, 0)');

      await save(design);
      await shop.reload();
      assert.equal(await widget.getByRole('heading', { name:'Fictional gift shop' }).count(), 1);
      assert.equal((await vars(widget))[0], 'rgb(64, 18, 104)');

      await save({ ...design, header:true, transparent:true, button:'#401268' });
      await shop.reload();
      assert.equal(await widget.locator('header.ssshop-header').count(), 0);
      assert.equal(await widget.getByText('Made for the rescue.', { exact:true }).count(), 0);
      assert.equal(await widget.getAttribute('data-ssshop-surface'), 'transparent');
      assert.equal((await vars(widget))[0], 'rgba(0, 0, 0, 0)');
      assert.deepEqual(await vars(widget.locator('.ssshop-personalise').filter({ visible:true }).first()), ['rgb(64, 18, 104)', 'rgb(255, 255, 255)']);
      const basketLink = widget.locator('.ssshop-cart-summary');
      assert.equal(await basketLink.isVisible(), true);
      assert.match(await basketLink.getAttribute('href'), /basket|page_id=/);
      assert.equal((await shop.goto(basket.href)).status(), 200);
      const checkout = shop.locator('.ssshop-basket .ssshop-checkout');
      assert.deepEqual(await vars(checkout), ['rgb(64, 18, 104)', 'rgb(255, 255, 255)']);
      assert.equal(await checkout.isEnabled(), false);
      console.log('PASS: shop settings save; independent title/header checkboxes, transparency with reversible custom colour, readable buttons, movable dialog, basket and host isolation verified.');
    } finally {
      await edit.goto(settings.href);
      await save(original);
    }
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
