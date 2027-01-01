const assert=require('node:assert/strict');
const {chromium,webkit}=require('playwright');
const {execFileSync}=require('node:child_process');
// Buffer each local HTTP response before the next WP mutation. Avoid Node fetch's
// Undici parser assertion with the disposable PHP server's closing connections.
const request=url=>new Promise((resolve,reject)=>{
 require('node:http').get(url,{agent:false},response=>{
  let body='';response.setEncoding('utf8');
  response.on('data',chunk=>body+=chunk);
  response.on('end',()=>resolve({status:response.statusCode,headers:{get:key=>response.headers[key.toLowerCase()]},text:async()=>body}));
  response.on('error',reject);
 }).on('error',reject);
});
const base=process.env.RPS_BASE || 'http://127.0.0.1:8086';
const wp=(...args)=>execFileSync('wp',['--path='+(process.env.RPS_WP_PATH || '/tmp/rps-wp'),...args],{encoding:'utf8'}).trim();
const available='/rescue/find-a-cat/', adopted='/rescue/success-stories/';
const configure=(code)=>wp('eval',code);
async function redirect(path,target) {
 const r=await request(base+path,{redirect:'manual'});
 assert.equal(r.status,302,path+' temporary redirect');
 assert.equal(r.headers.get('location'),base+target,path+' destination');
}
(async()=>{
 wp('eval-file',process.cwd()+'/tests/rps-ci-custom-pages.php');
 for(const [name,engine] of [['chromium',chromium],['webkit',webkit]]) {
  wp('option','update','rps_fixture_state','available');
  wp('option','update','rps_fixture_name','Mittens');
  for(const path of ['/adopt/mittens-test-42/','/adopt/42-mittens/','/happy-tails/?adopted=42','/cats/42/','/happy-tails/mittens-test-42/','/?rps_cat=42','/adopt/?rps_cat=42','/adopt/?cat=42',available+'old-name-test-42/']) await redirect(path,available+'mittens-test-42/');
  await redirect('/cats/43/',available+'cat-43-f43/');
  wp('option','update','rps_fixture_state','adopted');
  await redirect(available+'mittens-test-42/',adopted+'mittens-test-42/');
  wp('option','update','rps_fixture_state','available');
  await redirect(adopted+'mittens-test-42/',available+'mittens-test-42/');
  wp('option','update','rps_fixture_name','Renamed');
  await redirect(available+'mittens-test-42/',available+'renamed-test-42/');
  wp('option','update','rps_fixture_name','Mittens');
  const browser=await engine.launch();
  try {
   const nojs=await browser.newPage({javaScriptEnabled:false});
   await nojs.goto(base+available+'mittens-test-42/');
   assert.match(await nojs.locator('.rps-public-profile').innerText(),/Mittens[\s\S]*TEST-42[\s\S]*Fixture animal/);
   assert.equal(await nojs.locator('head link[rel=canonical]').count(),1);
   assert.equal(await nojs.locator('head link[rel=canonical]').getAttribute('href'),base+available+'mittens-test-42/');
   assert.equal(await nojs.locator('head meta[name=description]').count(),1);
   assert.match(await nojs.title(),/Mittens/);
   await nojs.goto(base+available);
   assert(await nojs.getByRole('link',{name:'Mittens',exact:true}).count());
   const sitemap=await (await request(base+'/wp-sitemap-rpsanimals-1.xml')).text();
   assert(sitemap.includes(base+available+'mittens-test-42/'));
   const standalone=await (await request(base+'/rps-animals-sitemap-1.xml')).text();
   assert(standalone.includes(base+available+'mittens-test-42/'));
   assert.equal((await request(base+available+'unknown-cat-999999/')).status,404);
   await nojs.close();
   const page=await browser.newPage({viewport:{width:390,height:844},reducedMotion:'reduce'});
   const errors=[],a11y=[];page.on('pageerror',e=>errors.push(e.message));
   await page.route('**/wp-json/plugin/v1/animal-image?**',r=>r.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="400" height="400"><rect width="400" height="400" fill="#e9ddee"/></svg>'}));
   async function scan(selector) {
    await page.addScriptTag({path:require.resolve('axe-core/axe.min.js')});
    const violations=await page.evaluate(async selector=>(await axe.run(document.querySelector(selector),{runOnly:{type:'tag',values:['wcag2a','wcag2aa','wcag21aa','wcag22aa']}})).violations.map(v=>({id:v.id,nodes:v.nodes.map(n=>n.target)})),selector);
    if (violations.length) console.log(JSON.stringify(violations,null,2));
    if (violations.length) a11y.push({selector,violations});
   }
   await page.goto(base+available);
   const link=page.locator('.asm-card-open').first();await link.waitFor();
   async function checkCard(selector) {
    const card=page.locator(selector).first();
    await card.waitFor();
    assert.equal(await card.evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(243, 248, 252)',selector);
    if (selector.includes('animal-card')) {
      const breed=card.locator('.rps-card-meta + .rps-card-breed');
      assert.equal(await breed.innerText(),'Domestic shorthair');
      assert((await breed.boundingBox()).y > (await card.locator('.rps-card-meta').boundingBox()).y);
    }
   }
   await checkCard('#asm-grid .rps-animal-card');
   assert.equal((await page.locator('#asm-grid .rps-card-link').first().innerText()).trim(),'Meet Mittens');
   await scan('#asm-adoptables-widget');
   await page.setViewportSize({width:1280,height:900});
   const toolbar=page.locator('[data-rps-toolbar-align]');
   for (const [value,css] of [['left','flex-start'],['centre','center'],['right','flex-end'],['space-between','space-between']]) {
    configure('$s=Plugin_UI_Suite_Plugin::get_settings();$s["adoptables"]["toolbar_alignment"]="'+value+'";update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);');
    await page.reload();await link.waitFor();
    assert.equal(await toolbar.evaluate(e=>getComputedStyle(e).justifyContent.replace('flow-start','flex-start').replace('flow-end','flex-end')),css);
   }
   assert.equal(await toolbar.evaluate(e=>getComputedStyle(e).backgroundColor),'rgba(0, 0, 0, 0)');
   await page.setViewportSize({width:390,height:844});
   await link.focus();await page.keyboard.press('Enter');
   const modal=page.locator('#asm-modal');await modal.waitFor({state:'visible'});
   await scan('#asm-modal');
   for(let i=0;i<30;i++){await page.keyboard.press('Tab');assert(await modal.evaluate(e=>e.contains(document.activeElement)),'focus stays inside modal');}
   const photo=await page.locator('#asm-modal-mainimg').boundingBox();assert(Math.abs(photo.width-photo.height)<3,'square available photo '+JSON.stringify(photo));
   await page.keyboard.press('Escape');
   assert.equal(new URL(page.url()).pathname,new URL(base+available).pathname);
   await page.waitForFunction(()=>document.activeElement===document.querySelector('.asm-card-open'));
   await page.locator('[data-favid="42"]').click();await page.locator('[data-favid="43"]').click();
   await page.locator('#asm-open-filters').press('Enter');
   await scan('#asm-filters-wrap');
   const home=page.locator('#asm-filter-home');
   await home.selectOption('yes');
   assert.deepEqual(await page.locator('#asm-grid .rps-card-name').allTextContents(),['Mittens']);
   await home.selectOption('no');
   assert.equal(await page.locator('#asm-grid [data-animalid="42"]').count(),0);
   await page.locator('#asm-reset-filters').click();
   assert.equal(await home.inputValue(),'');
   await page.locator('#asm-grid [data-animalid="42"]').first().waitFor();
   await page.locator('#asm-favourites-count-btn').press('Enter');
   await scan('#asm-favourites-modal');
   await page.keyboard.press('Escape');
   await page.waitForFunction(()=>document.activeElement===document.getElementById('asm-favourites-count-btn'));
   await page.locator('#asm-compare-favourites-btn').press('Enter');
   await scan('#asm-compare-modal');
   await page.keyboard.press('Escape');await page.keyboard.press('Escape');

   wp('option','update','rps_fixture_state','adopted');
   await page.goto(base+adopted+'mittens-test-42/');
   await page.locator('#asm-plugin-modal').waitFor({state:'visible'});
   await scan('#asm-plugin-modal');
   const storyHint=page.locator('#asm-plugin-modal-scroll-hint');
   assert.equal(await storyHint.isVisible(),true);
   assert.equal(await storyHint.evaluate(el=>el.nextElementSibling?.id),'asm-plugin-modal-details');
   const storyHeading=page.getByRole('heading',{name:'A little about me',exact:true});
   assert(await storyHint.evaluate((el)=>el.getBoundingClientRect().bottom<=el.nextElementSibling.getBoundingClientRect().top));
   assert.equal(await storyHeading.isVisible(),true);
   const adoptedPhoto=await page.locator('#asm-plugin-modal-mainimg').boundingBox();assert(Math.abs(adoptedPhoto.width-adoptedPhoto.height)<3,'square adopted photo '+JSON.stringify(adoptedPhoto));
   await page.keyboard.press('Escape');
   await checkCard('#asm-plugin-grid .rps-animal-card');
   const storyCard=page.locator('#asm-plugin-grid a.rps-animal-card').first();
   const storyLabel=(await storyCard.locator('.rps-card-name').textContent())+'’s story';
   assert.equal((await storyCard.locator('.rps-card-link').textContent()).trim(),storyLabel);
   assert.equal(await storyCard.getAttribute('aria-label'),storyLabel);
   for (const viewport of [{width:1280,height:900},{width:390,height:844}]) {
     await page.setViewportSize(viewport);
     const spacing=await page.locator('#asm-plugin-grid').evaluate(grid=>{
       const control=grid.previousElementSibling;
       const first=grid.querySelector('.rps-animal-card');
       return [first.getBoundingClientRect().top-control.getBoundingClientRect().bottom,
               parseFloat(getComputedStyle(grid).rowGap)];
     });
     assert(Math.abs(spacing[0]-spacing[1])<1,'Adopted spacing '+JSON.stringify(spacing));
   }
   await scan('#asm-successstories-widget');

   // Anonymous visitors must observe the suite toggle even if an older option
   // mirror is stale. A cross-origin preview's history cannot block the modal.
   const localListing=base+adopted;
   for (const [enabled,mirror,crossOrigin] of [[1,0,false],[1,1,true],[0,1,false]]) {
    const configuredBase=new URL(localListing);
    if(crossOrigin) configuredBase.protocol=configuredBase.protocol==='https:'?'http:':'https:';
    configure('$s=Plugin_UI_Suite_Plugin::get_settings();$s["global"]["adopted_page_url"]='+JSON.stringify(configuredBase.href)
     +';$s["adopted"]["enable_modals"]='+enabled+';update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);'
     +'$legacy=get_option(Plugin_Adopted_UI_Shortcode::OPT_KEY,[]);$legacy["enable_modals"]='+mirror
     +';update_option(Plugin_Adopted_UI_Shortcode::OPT_KEY,$legacy);');
    await page.goto(localListing);
    const adoptedCard=page.locator('#asm-plugin-grid a[data-animalid="42"]');
    await adoptedCard.waitFor();
    const adoptedModal=page.locator('#asm-plugin-modal');
    const profileUrl=await adoptedCard.getAttribute('href');
    assert.equal(new URL(profileUrl).pathname,new URL(base+adopted+'mittens-test-42/').pathname);
    if (!enabled) {
     assert.equal(await adoptedCard.getAttribute('aria-haspopup'),null);
     await adoptedCard.click();
     await page.waitForURL(profileUrl);
     assert.equal(await adoptedModal.isVisible(),false);
    } else {
     assert.equal(await adoptedCard.getAttribute('aria-haspopup'),'dialog');
     await adoptedCard.click();
     await adoptedModal.waitFor({state:'visible'});
     assert.equal(await page.locator('#asm-plugin-modal-name').textContent(),'Mittens');
     assert.equal(page.url(),crossOrigin?localListing:profileUrl);
     await page.keyboard.press('Escape');
     await adoptedModal.waitFor({state:'hidden'});
     assert.equal(page.url(),localListing);
    }
   }
   configure('$s=Plugin_UI_Suite_Plugin::get_settings();$s["adopted"]["enable_modals"]=1;update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);');
   wp('option','update','rps_fixture_state','available');
   for (const [path,selector] of [['/featured/','.asm-featured-animal-widget'],['/impact/','.plugin-stats-ui-wrap'],['/match/','.asm-adoption-quiz-widget'],['/shop/','.ssshop']]) {
    await page.goto(base+path);await page.locator(selector).waitFor();
    if (path==='/featured/') await page.locator('.rps-featured-card').first().waitFor();
    if (path==='/match/') {
      await page.locator('[id$="-asm-quiz-run"]').press('Enter');
      await page.locator('.rps-match-card').first().waitFor();
      assert((await page.locator('.rps-match-card').first().getAttribute('href')).startsWith(base+available));
    }
    await checkCard({'/featured/':'.rps-featured-card','/impact/':'.rps-impact-card','/match/':'.rps-match-card','/shop/':'.ssshop-card'}[path]);
    await scan(selector);
    if (path==='/featured/') {
      await page.locator('.rps-featured-link').first().click();
      await page.locator('#asm-modal-name').filter({hasText:'Mittens'}).waitFor({state:'visible'});
      assert.equal(page.url(),base+available+'mittens-test-42/','Featured button opens correct animal profile');
      configure('$s=Plugin_UI_Suite_Plugin::get_settings();$s["featured"]["transparent_background"]=1;$s["featured"]["hide_header"]=1;update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);');
      await page.goto(base+path);await page.locator('.rps-featured-link').first().waitFor();
      assert.equal(await page.locator('.rps-featured-heading').count(),0);
      assert.equal(await page.locator(selector).evaluate(e=>getComputedStyle(e).backgroundColor),'rgba(0, 0, 0, 0)');
      await scan(selector);
      await page.locator('.rps-featured-link').first().press('Enter');
      await page.locator('#asm-modal-name').filter({hasText:'Mittens'}).waitFor({state:'visible'});
      configure('$s=Plugin_UI_Suite_Plugin::get_settings();$s["featured"]["transparent_background"]=0;$s["featured"]["hide_header"]=0;update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);');
    }
    if (path==='/shop/') {
      const trigger=page.locator('.ssshop-personalise').first();await trigger.focus();await page.keyboard.press('Enter');
      const dialog=page.locator('[data-ssshop-modal]:visible');await dialog.waitFor();
      await scan('[data-ssshop-modal]:not([hidden])');
      for(let i=0;i<40;i++){await page.keyboard.press('Tab');assert(await dialog.evaluate(e=>e.contains(document.activeElement)));}
      await page.keyboard.press('Escape');await page.waitForFunction(()=>document.activeElement===document.querySelector('.ssshop-personalise'));
    }
   }
   configure('$s=Plugin_UI_Suite_Plugin::get_settings();$s["global"]["adoptables_page_url"]=home_url("/");update_option("show_on_front","page");update_option("page_on_front",get_page_by_path("rescue/find-a-cat")->ID);update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);');
   await redirect(available+'mittens-test-42/','/mittens-test-42/');
   assert((await(await request(base+'/mittens-test-42/')).text()).includes('rps-public-profile-title'));
   configure('$s=Plugin_UI_Suite_Plugin::get_settings();$s["global"]["adoptables_page_url"]=home_url("/rescue/find-a-cat/");update_option("show_on_front","posts");update_option("page_on_front",0);update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);');
   assert.deepEqual(errors,[]);
   assert.deepEqual(a11y,[],name+' complete widget accessibility scans');
   console.log('PASS '+name+': custom nested pages, status/rename redirects, no-JS profile/listing, canonical/meta/sitemap, keyboard, axe WCAG 2.2 tags, alignment, both square galleries');
  } finally {await browser.close();}
 }
})().catch(e=>{console.error(e);process.exitCode=1});
