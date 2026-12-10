const assert = require('node:assert/strict');
const { webkit, chromium } = require('playwright');

(async () => {
  const base = new URL(process.env.SHOP_TEST_BASE);
  assert.equal(base.hostname, '127.0.0.1', 'Disposable loopback WordPress only');
  const testWebkit = !!process.env.WEBKIT_PATH;
  const browser = testWebkit ? await webkit.launch({ executablePath:process.env.WEBKIT_PATH })
      : await chromium.launch({ executablePath:process.env.CHROMIUM_PATH || '/usr/bin/chromium', args:['--no-sandbox'] });
  try {
    for (const width of [1440, 390, 320]) {
      const context = await browser.newContext({viewport:{width,height:844},isMobile:width<500,hasTouch:width<500,reducedMotion:'reduce'});
      await context.route('**/*', route => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
      const page = await context.newPage();
      page.setDefaultTimeout(6500);
      const errors = [];
      page.on('pageerror', e => errors.push(e.message));
      try {
        assert((await page.goto(new URL('/shop-scroll-fixture/',base).href)).ok());
        const open = page.getByRole('button',{name:'Personalise & Send'}).first();
        await (width<500 ? open.tap() : open.press('Enter'));
        const dialog = page.getByRole('dialog');
        await dialog.waitFor();
        assert.equal(await dialog.locator('h2').evaluate(e => e===document.activeElement), true, 'Initial focus does not activate mobile keyboard');
        await page.keyboard.press('Shift+Tab');
        assert.equal(await dialog.getByRole('button',{name:'Add to basket'}).evaluate(e=>e===document.activeElement),true);
        await page.keyboard.press('Tab');
        assert.equal(await dialog.getByRole('button',{name:'Close personalisation'}).evaluate(e=>e===document.activeElement),true);
        assert.deepEqual(await dialog.locator('.ssshop-step-title').allTextContents(),['1 Write your message','2 Who is it for?','3 Your details and delivery']);
        const design = dialog.locator('.ssshop-design-tools');
        const more = dialog.locator('.ssshop-optional-tools').nth(1);
        assert.equal(await design.getAttribute('open'), null);
        assert.equal(await more.getAttribute('open'), null);
        assert.equal(await dialog.locator('[data-text-font]').isVisible(), false);
        assert.equal(await dialog.getByRole('button',{name:'Add to basket'}).isVisible(), true);
        const message = dialog.getByRole('textbox',{name:/^Your message/});
        await dialog.getByRole('button',{name:'Add to basket'}).click();
        assert.match(await dialog.getByRole('alert').innerText(),/Write a message/);
        assert.equal(await message.evaluate(e=>e===document.activeElement),true);

        await message.pressSequentially('Here is a fictional message.');
        assert.equal(await message.inputValue(),'Here is a fictional message.');
        const block = dialog.locator('[data-preview-text-block]').first();
        assert.match(await block.innerText(),/Here is a fictional message/);
        if(width<500) {
          const enlarge = dialog.getByRole('button',{name:'Enlarge preview'});
          await enlarge.tap();
          assert.equal(await dialog.getByRole('button',{name:'Shrink preview'}).getAttribute('aria-expanded'),'true');
          await dialog.getByRole('button',{name:'Shrink preview'}).tap();
        }
        await dialog.getByRole('button',{name:'Front',exact:true}).click();
        assert.equal(await dialog.getByRole('button',{name:'Front',exact:true}).getAttribute('aria-pressed'),'true');
        await dialog.getByRole('button',{name:'Inside',exact:true}).click();
        await design.locator('summary').click();
        assert.equal(await design.getAttribute('open'),'');
        const styling = dialog.locator('[data-text-font]');
        await styling.selectOption('serif');
        assert.match(await block.evaluate(e=>e.style.fontFamily), /Georgia/);
        await dialog.getByRole('button',{name:'Bold',exact:true}).click();
        await block.focus();
        await page.keyboard.press('ArrowRight');
        assert.equal(await block.evaluate(e=>e.style.left),'51%');
        await dialog.getByRole('button',{name:'+ Add page',exact:true}).click();
        await message.fill('A second page');
        await dialog.getByRole('button',{name:'+ Add sticker',exact:true}).click();
        await dialog.locator('[data-add-sticker="🐾"]').click();
        assert.equal(await dialog.locator('.ssshop-preview-sticker').count(),1);
        await dialog.getByRole('button',{name:'Page 1',exact:true}).click();
        assert.equal(await message.inputValue(),'Here is a fictional message.');
        await more.locator('summary').click();
        assert.equal(await dialog.getByRole('radio',{name:'Standard card',exact:true}).isChecked(),true);
        if(width!==320) await dialog.getByRole('radio',{name:'Group card',exact:true}).check();
        await dialog.getByLabel('Card opening animation').selectOption('confetti');
        await dialog.locator('[name=recipient_name]').fill('Fictional Rescue');
        await dialog.locator('[name=recipient_email]').fill('recipient@example.invalid');
        await dialog.locator('[name=sender_name]').fill('Fictional Sender');
        await dialog.locator('[name=buyer_email]').fill('sender@example.invalid');
        await dialog.getByRole('checkbox',{name:/Allow the recipient/}).check();
        assert.equal(await dialog.locator('.ssshop-fields').evaluate(e=>e.scrollWidth<=e.clientWidth+1),true,'No horizontal overflow while tools are open');
        const sent = page.waitForResponse(response => response.request().method()==='POST' && response.request().postData()?.includes('action=ssshop_add_cart'));
        await dialog.getByRole('button',{name:'Add to basket'}).click();
        const response = await sent;
        const result = await response.json();
        assert(result.success, result.data?.message || 'Fictional basket accepted; checkout never opened');
        const payload = new URLSearchParams(response.request().postData());
        assert.equal(payload.get('card_mode'),width===320?'standard':'group');
        assert.equal(payload.get('share_buyer_email'),'yes');
        assert.equal(payload.get('card_reveal'),'confetti');
        const card = JSON.parse(payload.get('card_pages'));
        assert.equal(card[0].blocks[0].text,'Here is a fictional message.');
        assert.equal(card[0].blocks[0].font,'serif');
        assert.equal(card[0].blocks[0].bold,true);
        assert.equal(card[0].blocks[0].x,51);
        assert.equal(card[1].blocks[0].text,'A second page');
        assert.equal(card[1].blocks[1].sticker,'🐾');
        await dialog.waitFor({state:'hidden'});
        assert.equal(await open.evaluate(e=>e===document.activeElement),true,'Focus returned to product');
        assert.deepEqual(errors,[]);
        console.log('Guided e-card passes at '+width+'px.');
      } finally {
        await context.close();
      }
    }
  } finally {
    await browser.close();
  }
})().catch(error=>{console.error(error);process.exitCode=1;});
