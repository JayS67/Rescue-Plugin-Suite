/* Render the real shortcode output from adoptables-preview.php. Only fixture
   feed responses and sample photographs are supplied; no live site is touched. */
const { chromium }=require('playwright');
const fs=require('fs'), path=require('path'), assert=require('node:assert/strict');
const root=path.join(__dirname,'..');
const markup=fs.readFileSync(process.env.RPS_ADOPTABLES_FIXTURE,'utf8');
const css=['utilities.css','frontend.css','widget-layouts.css','widget-experiences.css','brand.css'].map(p=>fs.readFileSync(path.join(root,'assets/css',p),'utf8')).join('\n');
const js=['shared-modal.js','widget-layouts.js'].map(p=>fs.readFileSync(path.join(root,'assets/js',p),'utf8')).join('\n');
const names=['Saffron','Jaffa','Dusty','Nutella','Disney','Princess','Biscuit','Milo','Willow','Ruby'];
const ages=['2 years 4 months','1 year 3 months','3 years 6 months','6 years','1 year 4 months','1 year 4 months'];
const sexes=['Female','Male','Female','Male','Female','Female'];
const animals=names.map((name,i)=>({ANIMALID:100+i,ANIMALNAME:name,ANIMALAGE:ages[i%6],SEXNAME:sexes[i%6],CODE:'DEMO-'+(i+1),SPECIESID:2,SPECIESNAME:'Cat',BREEDNAME:'Domestic shorthair',DAYSONSHELTER:90-i*3,WEBSITEIMAGECOUNT:1,ANIMALCOMMENTS:'Sample profile for illustration only. '+name+' is waiting for a caring home. Contact the rescue to learn more about their individual needs.',primary_reservation_status:[4,5].includes(i)?'pending adoption':'',has_active_reservation:[4,5].includes(i)}));
(async()=>{
 const b=await chromium.launch({headless:true,...(process.env.RPS_CHROMIUM?{executablePath:process.env.RPS_CHROMIUM,args:['--no-sandbox','--disable-dev-shm-usage','--no-zygote','--in-process-gpu']}:{} )});
 try{
 const page=await b.newPage({reducedMotion:'reduce'});const errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.route('https://fixture.test/**',async r=>{
   const url=new URL(r.request().url());
   if(url.pathname.endsWith('/adoptables'))return r.fulfill({json:animals});
   if(url.pathname.endsWith('/animal-image')){
     const i=(Number(url.searchParams.get('animalid'))-100)%6+1;
     const file=process.env.RPS_GALLERY_PHOTOS&&path.join(process.env.RPS_GALLERY_PHOTOS,i+'.jpg');
     if(file&&fs.existsSync(file))return r.fulfill({path:file,contentType:'image/jpeg'});
     return r.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="400" height="400"><rect width="400" height="400" fill="#e6d7ed"/><circle cx="200" cy="200" r="120" fill="#ab83c1"/></svg>'});
   }
   if(url.pathname.endsWith('admin-ajax.php'))return r.fulfill({json:{success:true}});
   return r.fulfill({contentType:'text/html',body:'<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>html,body{margin:0;background:#fff;font-family:Arial,sans-serif}'+css+'</style><script>'+js+'</script></head><body>'+markup+'</body></html>'});
 });
 for(const [w,h] of [[390,844],[375,667],[320,568],[768,1024],[1440,900],[844,390]]){
   await page.setViewportSize({width:w,height:h});await page.goto('https://fixture.test/');
   const gallery=page.locator('#asm-adoptables-widget');
   await gallery.locator('.asm-card-open').first().waitFor();
   const metrics=await gallery.evaluate(el=>({count:el.querySelectorAll('.rps-animal-card').length,scroll:el.scrollHeight,client:el.clientHeight,height:el.getBoundingClientRect().height,heading:el.querySelector('h2').getBoundingClientRect().height,nav:el.querySelector('#asm-next-bottom').getBoundingClientRect().bottom,photos:[...el.querySelectorAll('.rps-card-media img')].map(img=>[img.offsetWidth,img.offsetHeight]),label:el.querySelector('#asm-page-label-bottom').textContent}));
   console.log(w,h,JSON.stringify(metrics));
   assert(metrics.count>0);assert(metrics.heading>10,'Heading remains visible');assert(metrics.height<=h+1,'Widget cap');
   if(w===390){assert.equal(metrics.count,6,'Six cats with header');assert(metrics.nav<=h+1,'Pager fits alongside heading');assert(metrics.scroll<=metrics.client+3,'No vertical scroll within typical phone');}
   {
     await gallery.locator('.rps-card-media img').evaluateAll(imgs=>Promise.all(imgs.map(img=>img.decode())));
     if(process.env.RPS_SCREENSHOT_DIR&&w===390) await gallery.screenshot({path:path.join(process.env.RPS_SCREENSHOT_DIR,'Adoptables-Header-Six-Cats.png')});
     if(w===390){
       await gallery.locator('#asm-open-filters').click();
       const filters=page.locator('#asm-filters-panel');
       await filters.waitFor({state:'visible'});
       const box=await filters.boundingBox();assert(box.y>=0&&box.y+box.height<=h+1,'Filter modal fits viewport');
       if(process.env.RPS_SCREENSHOT_DIR) await page.screenshot({path:path.join(process.env.RPS_SCREENSHOT_DIR,'Filters-Modal-Mobile.png')});
       await page.locator('#asm-close-filters').click();
     }
     await gallery.locator('.asm-card-open').first().click();
     await page.locator('#asm-modal-panel').waitFor({state:'visible'});
     await page.locator('#asm-modal-mainimg').evaluate(img=>img.decode());
     assert.equal(await page.locator('#asm-modal').getAttribute('aria-hidden'),'false');
     assert.equal(await page.locator('#asm-modal-name').textContent(),'Saffron');
     const modalTheme=await page.locator('#asm-modal').getAttribute('data-rps-theme');
     assert(modalTheme==='editorial'||modalTheme==='classic','Dialog carries its preset independently of the gallery');
     const panelBox=await page.locator('#asm-modal-panel').boundingBox();
     assert(panelBox.y>=-1&&panelBox.y+panelBox.height<=h+1,'Profile panel fits viewport');
     for(const button of await page.locator('#asm-modal-header-actions button:visible').all()){
       const box=await button.boundingBox();assert(box.x>=panelBox.x&&box.x+box.width<=panelBox.x+panelBox.width,'Header action fits horizontally');
     }
     if(modalTheme==='editorial'){
       assert.equal(await page.locator('#asm-modal .rps-dialog-kicker').isVisible(),true);
       const colours=await page.locator('#asm-modal-next-animal').evaluate(el=>({bg:getComputedStyle(el).backgroundColor,fg:getComputedStyle(el.querySelector('span')).color}));
       assert.notEqual(colours.bg,colours.fg,'Next button must have legible text');
       const applyColour=await page.locator('#asm-apply-toggle-top').evaluate(el=>getComputedStyle(el).backgroundColor);
       assert.equal(applyColour,process.env.RPS_CUSTOM_MODAL?'rgb(65, 23, 105)':'rgb(255, 189, 89)','Accent default or preserved configured apply colour');
     }
     const checkNav=async()=>{
       const panel=await page.locator('#asm-modal-panel').boundingBox();
       for(const selector of ['#asm-modal-prev-animal','#asm-modal-next-animal']){
         const button=page.locator(selector);if(!await button.isVisible()) continue;
         const box=await button.boundingBox();assert(box.x>=panel.x&&box.x+box.width<=panel.x+panel.width-2,'Modal navigation must not be clipped');assert(box.y+box.height<=panel.y+panel.height,'Modal navigation fits vertically');
       }
     };
     await checkNav();
     if(process.env.RPS_SCREENSHOT_DIR&&[390,1440].includes(w)) await page.screenshot({path:path.join(process.env.RPS_SCREENSHOT_DIR,w===390?'Animal-Modal-Mobile.png':'Animal-Modal-Desktop.png')});
     if(w===390&&process.env.RPS_SCREENSHOT_DIR){
       await page.locator('#asm-modal-scroll').evaluate(el=>el.scrollTop=el.scrollHeight);
       await page.screenshot({path:path.join(process.env.RPS_SCREENSHOT_DIR,'Animal-Modal-Mobile-Details.png')});
     }
     await page.locator('#asm-modal-next-animal').click();
     assert.equal(await page.locator('#asm-modal-name').textContent(),'Jaffa');await checkNav();
     await page.keyboard.press('Escape');await page.locator('#asm-modal-panel').waitFor({state:'hidden'});
   }
 }
 assert.deepEqual(errors,[]);
 }finally{await b.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
