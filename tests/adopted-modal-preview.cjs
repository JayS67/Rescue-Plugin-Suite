/* Exercise the rendered adoption-story shortcode with a fixture feed. */
const {chromium}=require('playwright');
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const markup=fs.readFileSync(process.env.RPS_ADOPTED_FIXTURE,'utf8');
const root=path.join(__dirname,'..');
const css=['utilities.css','frontend.css','widget-layouts.css','widget-experiences.css','brand.css'].map(p=>fs.readFileSync(path.join(root,'assets/css',p),'utf8')).join('\n');
const js=['shared-modal.js','widget-layouts.js'].map(p=>fs.readFileSync(path.join(root,'assets/js',p),'utf8')).join('\n');
const year=new Date().getFullYear();
const animals=['Biscuit','Milo','Willow'].map((name,i)=>({ANIMALID:100+i,ANIMALNAME:name,ANIMALAGE:'3 years',SEXNAME:i===0?'Female':'Male',BREEDNAME:'Domestic shorthair',CODE:'DEMO-'+(i+1),WEBSITEIMAGECOUNT:1,MOVEMENTDATE:year+'-11-'+(28-i),ANIMALCOMMENTS:'Illustrative adoption story, not a real rehoming record. '+name+' has begun a new chapter in a loving home.'}));
(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.RPS_CHROMIUM?{executablePath:process.env.RPS_CHROMIUM,args:['--no-sandbox','--disable-dev-shm-usage','--no-zygote','--in-process-gpu']}: {})});
 try{
  const page=await browser.newPage({reducedMotion:'reduce'});const errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.route('https://fixture.test/**',async route=>{
   const url=new URL(route.request().url());
   if(url.pathname.endsWith('/adoptions'))return route.fulfill({json:animals});
   if(url.pathname.endsWith('/animal-image')){
    const photo=process.env.RPS_GALLERY_PHOTOS&&path.join(process.env.RPS_GALLERY_PHOTOS,((Number(url.searchParams.get('animalid'))-100)%6+1)+'.jpg');
    if(photo&&fs.existsSync(photo))return route.fulfill({path:photo,contentType:'image/jpeg'});
    return route.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="400" height="400"><rect width="400" height="400" fill="#e6d7ed"/></svg>'});
   }
   if(url.pathname.endsWith('admin-ajax.php'))return route.fulfill({json:{success:true}});
   return route.fulfill({contentType:'text/html',body:'<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;font-family:Arial,sans-serif}'+css+'</style><script>'+js+'</script></head><body>'+markup+'</body></html>'});
  });
  for(const [w,h] of [[390,844],[320,568],[1440,900],[844,390]]){
   await page.setViewportSize({width:w,height:h});await page.goto('https://fixture.test/');
   const card=page.locator('#asm-plugin-grid [data-animalid]').first();await card.waitFor();await card.click();
   const popup=page.locator('#asm-plugin-modal-panel');await popup.waitFor({state:'visible'});
   assert.equal(await page.locator('#asm-plugin-modal').getAttribute('data-rps-theme'),'editorial');
   assert.equal(await page.locator('#asm-plugin-modal-name').textContent(),'Biscuit');
   assert.equal(await page.locator('#asm-plugin-modal .rps-dialog-detail-heading').isVisible(),true);
   const box=await popup.boundingBox();assert(box.y>=0&&box.y+box.height<=h+1);
   const next=page.locator('#asm-plugin-modal-next-animal'),nav=await next.boundingBox();
   assert(nav.x+nav.width<=box.x+box.width&&nav.y+nav.height<=box.y+box.height);
   const colours=await next.evaluate(el=>({bg:getComputedStyle(el).backgroundColor,fg:getComputedStyle(el.querySelector('span')).color}));assert.notEqual(colours.bg,colours.fg);
   await page.locator('#asm-plugin-modal-mainimg').evaluate(img=>img.decode());
   if(process.env.RPS_SCREENSHOT_DIR&&w===390) await page.screenshot({path:path.join(process.env.RPS_SCREENSHOT_DIR,'StraySafe-Editorial-Adoption-Story.png')});
   await next.click();assert.equal(await page.locator('#asm-plugin-modal-name').textContent(),'Milo');
   await page.keyboard.press('Escape');await popup.waitFor({state:'hidden'});
   console.log('Adoption story modal:',w,h,'passed');
  }
  assert.deepEqual(errors,[]);
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
