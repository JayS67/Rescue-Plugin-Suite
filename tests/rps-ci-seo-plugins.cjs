// Run only against the disposable WP fixture after activating one SEO plugin.
const assert=require('node:assert/strict');
const {chromium}=require('playwright');
(async()=>{
 const base='http://127.0.0.1:8086';
 const url=base+'/rescue/find-a-cat/mittens-test-42/';
 const browser=await chromium.launch();
 try {
  const page=await browser.newPage({javaScriptEnabled:false});
  const r=await page.goto(url);assert.equal(r.status(),200);
  console.log(process.env.RPS_SEO_PLUGIN+' head diagnostics: '+await page.locator('head').evaluate(e=>Array.from(e.querySelectorAll('meta,link[rel=canonical]')).map(n=>n.outerHTML).join('\n')));
  assert.equal(await page.locator('head link[rel=canonical]').count(),1,'One canonical with '+process.env.RPS_SEO_PLUGIN);
  assert.equal(await page.locator('head link[rel=canonical]').getAttribute('href'),url);
  assert.equal(await page.locator('head meta[name=description]').count(),1);
  assert.equal(await page.locator('head meta[property="og:url"]').count(),1);
  assert.equal(await page.locator('head meta[property="og:url"]').getAttribute('content'),url);
  assert.match(await page.title(),/Mittens/);
  assert.match(await page.locator('.rps-public-profile').innerText(),/Fixture animal/);
  const index=await(await fetch(base+(process.env.RPS_SEO_PLUGIN==='rank-math-unconfigured'?'/rps-animals-sitemap.xml':'/sitemap_index.xml'))).text();
  assert(index.includes(base+'/rps-animals-sitemap-1.xml'),'Animal sitemap included in '+process.env.RPS_SEO_PLUGIN+' index: '+index.slice(0,1500));
  const sitemap=await(await fetch(base+'/rps-animals-sitemap-1.xml')).text();
  assert(sitemap.includes(url));
  console.log('PASS '+process.env.RPS_SEO_PLUGIN+': one correct canonical/description/social URL and live sitemap index integration');
 } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
