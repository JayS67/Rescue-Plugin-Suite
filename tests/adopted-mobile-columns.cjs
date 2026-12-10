/* Disposable WordPress with 13 adopted cats and saved mobile settings of 3 columns/2 rows. */
const assert=require('node:assert/strict');
const {webkit,devices}=require('playwright');
const base=process.env.RPS_BASE||'http://127.0.0.1:8086';
if(!/^http:\/\/127\.0\.0\.1:\d+$/.test(base)) throw new Error('Loopback fixture only');
(async()=>{
 const browser=await webkit.launch({executablePath:process.env.RPS_WEBKIT||undefined});
 try {
  const page=await browser.newPage(devices['iPhone 13']);
  await page.route('**/*',r=>new URL(r.request().url()).origin===base?r.continue():r.abort());
  await page.goto(base+'/happy-tails/');
  const root=page.locator('#asm-successstories-widget');
  const grid=root.locator('#asm-plugin-grid');
  const cards=grid.locator('.rps-animal-card');
  await cards.first().waitFor();
  const layout=await grid.evaluate(el=>{
    const row=[]; let origin;
    for(const child of el.querySelectorAll('.rps-animal-card')){
      const r=child.getBoundingClientRect();
      if(origin===undefined) origin=r.top;
      if(Math.abs(origin-r.top)<2) row.push(r.x);
    }
    return {cols:row.length,width:el.clientWidth,visible:el.querySelectorAll('.rps-animal-card').length};
  });
  assert.equal(await root.evaluate(el=>getComputedStyle(el).getPropertyValue('--plugin-cols-m').trim()),'3','Configured mobile columns');
  assert.equal(layout.cols,3,'Expected 3 columns, measured '+JSON.stringify(layout));
  assert.equal(layout.visible,6,'Two rows fit this viewport');
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
  const number=root.locator('#asm-plugin-page-label-bottom');
  assert.equal(await number.textContent(),'Page 1 of 3');
  await root.locator('#asm-plugin-next-bottom').tap();
  await number.filter({hasText:'Page 2 of 3'}).waitFor();
  assert.equal(await cards.count(),6);
  await root.locator('#asm-plugin-next-bottom').tap();
  await number.filter({hasText:'Page 3 of 3'}).waitFor();
  assert.equal(await cards.count(),1);
  await page.setViewportSize({width:320,height:700});
  await page.goto(base+'/happy-tails/');
  await cards.first().waitFor();
  const narrow = await grid.evaluate(el=>getComputedStyle(el).gridTemplateColumns.trim().split(/\s+/).length);
  assert.equal(narrow,1,'Very narrow embed keeps its existing readable-card fallback');
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),true);
  console.log('PASS WebKit 390px: 3 × 2, pagination 6/6/1; 320px: existing single-column fallback without overflow.');
 } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
