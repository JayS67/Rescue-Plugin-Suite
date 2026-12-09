/* Exercises the production card renderer and pagination functions with fixture
   animals and the production styles, without requiring real ASM/WordPress. */
const fs = require('fs');
const path = require('path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const rootPath = path.join(__dirname,'..');
const php = fs.readFileSync(path.join(rootPath,'includes/modules/adoptables/class-module.php'),'utf8');
const css = ['utilities.css','frontend.css','widget-layouts.css','widget-experiences.css','brand.css'].map(p=>fs.readFileSync(path.join(rootPath,'assets/css',p),'utf8')).join('\n');
const fit = fs.readFileSync(path.join(rootPath,'assets/js/widget-layouts.js'),'utf8');
const between = (a,b) => php.slice(php.indexOf(a),php.indexOf(b,php.indexOf(a)));
const renderer = between('  function slugifyPart(', '  function modalUrl(') + between('  function currentDevice(){','  function parsePossibleJson(') + between('  function cardExcerpt(','  let currentModalIndex');
const names=['Saffron','Jaffa','Dusty','Nutella','Disney','Princess','Biscuit','Milo'];
const ages=['2 years 4 months','1 year 3 months','3 years 6 months','6 years','1 year 4 months','1 year 4 months'];
const animals=names.map((name,i)=>({ANIMALID:i+1,ANIMALNAME:name,ANIMALAGE:ages[i%6],SEXNAME:i%2?'Male':'Female',BREEDNAME:'Domestic shorthair',ANIMALCOMMENTS:'A lovely cat.',pending:i===4||i===5}));
const photos = process.env.RPS_GALLERY_PHOTOS;
const images = animals.map((_,i)=>photos? 'data:image/jpeg;base64,'+fs.readFileSync(path.join(photos,(i%6+1)+'.jpg')).toString('base64'):'data:image/svg+xml,'+encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="240" height="240"><rect width="240" height="240" fill="#e5d9eb"/><circle cx="120" cy="120" r="60" fill="#b59abe"/></svg>'));
function html(showHeader,hasBreed,fitOn=true,liveSettings=false,showCardBreed=true){
 const order=['image','reservation_badge','name_meta',...(hasBreed?['breed_line']:[]),'favourite_button'];
 const heading='<div class="rps-widget-heading text-center mb-6"><p class="rps-eyebrow rps-widget-title">Find your companion</p><div class="flex flex-wrap items-center justify-center gap-2 mb-2"><h2 class="rps-widget-title text-2xl font-extrabold">Meet our adoptable cats</h2></div><p class="rps-widget-subtitle text-base font-semibold">Longest in our care are shown first</p><p id="asm-adoptables-status" role="status" style="display:none;"></p></div>';
 const navigation='<div class="flex items-center justify-between gap-3 mt-8"><button id="asm-prev-bottom" class="w-11 h-11 rounded-xl" aria-label="Previous">❮</button><span id="asm-page-label-bottom" class="text-sm font-semibold"></span><button id="asm-next-bottom" class="w-11 h-11 rounded-xl" aria-label="Next">❯</button></div>';
 const viewSwitch='<div class="rps-view-switch" role="group" aria-label="Animal display view"><span>View</span><button type="button" data-rps-select-view="grid" aria-pressed="true">Grid</button><button type="button" data-rps-select-view="list" aria-pressed="false">List</button></div>';
 const toolbar='<div class="rps-widget-toolbar flex justify-end mb-5"><button aria-label="Filters">☰ &nbsp; Filters</button></div>';
 const code = [
 'const ROOT=document.getElementById("asm-adoptables-widget");',
 'const qs=id=>document.getElementById(id);',
 'const images='+JSON.stringify(images)+';',
 'const allCats='+JSON.stringify(animals)+';let filteredCats=allCats.slice(),pageIndex=0;',
 'const ASM_WIDGET={cols:{m:2,t:3,d:4},rows:{m:3,t:3,d:3},gaps:{m:{x:18,y:18},t:{x:24,y:24},d:{x:24,y:24}},builderCardOrder:'+JSON.stringify(order)+',showCardBreed:'+showCardBreed+',enableFavourites:'+liveSettings+',favouriteButtonPosition:"top_left",brandColor:"#401268",enableModals:false};',
 'const getCatId=a=>String(a.ANIMALID), safeText=v=>String(v||""), escHtml=v=>String(v).replace(/[&<>"\']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;","\\\"":"&quot;","\'":"&#39;"}[c])), escAttr=escHtml;',
 'const getReservationInfo=a=>({show:a.pending,label:"Enquiries Active"}),reservationBadgePositionClasses=()=>"top-2 left-2",isFavourite=()=>false,setDiagnosticStage=()=>{},updateStableHeight=()=>{},toggleFavourite=()=>{};',
 ].join('\n')+renderer.replace('return `'+ '${ASM_WIDGET.imageProxyBase}?animalid='+ '${id}&seq='+ '${s}`;','return images[Number(animalid)-1];')+'\nwindow.renderPage=renderPage;renderPage();qs("asm-prev-bottom").onclick=()=>{pageIndex--;renderPage()};qs("asm-next-bottom").onclick=()=>{pageIndex++;renderPage()};';
 return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;background:#fff;font-family:Arial,sans-serif;color:#334155}button{min-width:44px;min-height:44px;border:2px solid #401268;border-radius:12px;background:white;color:#401268;font-weight:bold}button:disabled{opacity:.4}.rps-widget-toolbar button{padding:0 12px}.rps-card-name{font-size:16px;font-weight:750}.rps-widget{background:#fcf5fd}'+css+(liveSettings?'body #asm-adoptables-widget{width:80%;margin:auto} #asm-adoptables-widget p{padding-bottom:1em} #asm-adoptables-widget h3{padding-bottom:10px}':'')+'</style></head><body><div id="asm-adoptables-widget" class="rps-widget" data-rps-ui data-rps-theme="editorial" data-rps-transparent="'+liveSettings+'" data-rps-view-switch="'+liveSettings+'" data-rps-fit="'+fitOn+'" data-rps-show-titles="'+showHeader+'" data-rps-show-subtitles="'+showHeader+'" data-rps-show-footers="'+showHeader+'" data-rps-layout="grid" data-rps-view="grid" style="--asm-brand:#401268;--asm-card-border-color:#401268;--asm-card-border-width:2px;--rps-banner-ink:white"><div class="rps-widget-shell max-w-6xl mx-auto px-4 py-8">'+heading+(liveSettings?'<div class="rps-gallery-controls">'+viewSwitch+toolbar+'</div>':toolbar)+'<div id="asm-grid-wrap"><div id="asm-grid" class="grid"></div></div>'+navigation+'<div class="text-center mt-8"><p class="rps-widget-footer text-sm font-medium">Every adoption changes a life. Thank you for supporting rescue work.</p></div></div></div><script>'+fit+'\n;(()=>{'+code+'})();</script></body></html>';
}
(async()=>{
 const browser=await chromium.launch({headless:true,...(process.env.RPS_CHROMIUM?{executablePath:process.env.RPS_CHROMIUM,args:['--no-sandbox','--disable-dev-shm-usage','--no-zygote','--in-process-gpu'] }:{})});
 try{
 const page=await browser.newPage({reducedMotion:'reduce'});const errors=[];page.on('pageerror',e=>errors.push(e.message));
 for(const [width,height] of [[390,844],[375,667],[320,568],[768,1024],[1440,900],[844,390]]){
  for(const [header,breed] of [[false,false],[true,true]]){
   await page.setViewportSize({width,height});await page.setContent(html(header,breed));
   const widget=page.locator('#asm-adoptables-widget');
   const metrics=await widget.evaluate(el=>({scroll:el.scrollHeight,client:el.clientHeight,height:el.getBoundingClientRect().height,count:el.querySelectorAll('.rps-animal-card').length,photos:[...el.querySelectorAll('.rps-card-media img')].map(img=>[img.getBoundingClientRect().width,img.getBoundingClientRect().height]),page:el.querySelector('#asm-page-label-bottom').textContent,nav:el.querySelector('#asm-next-bottom').getBoundingClientRect().bottom}));
   console.log(width,height,header,breed,metrics);
   assert(metrics.count>=1);
   const panelHeights=await widget.locator('.rps-card-details').evaluateAll(els=>els.map(el=>el.getBoundingClientRect().height));
   assert(Math.max(...panelHeights)-Math.min(...panelHeights)<=1,'Card information panels align');
   assert(metrics.height<=height+1,'Widget exceeds viewport');
   assert(metrics.nav<=height+1,'Pagination must remain on screen');
   assert(metrics.photos.every(([w,h])=>w>50&&h>=60),'Photos remain visible');
   assert(metrics.scroll<=metrics.client+2,'No inner scrolling for ordinary fixture data');
   if(width===390) assert.equal(metrics.count,6,'Six cats should fit a typical phone');
   const firstPage=await widget.locator('.rps-card-name').allTextContents();
   if(await widget.locator('#asm-next-bottom').isEnabled()){
    const before = await widget.boundingBox();
    await widget.locator('#asm-next-bottom').click();const second=await widget.locator('.rps-card-name').allTextContents();assert(!second.some(n=>firstPage.includes(n)));
    const after = await widget.boundingBox();
    assert(Math.abs(before.height-after.height)<=2, 'Partial page must retain widget height');
    await widget.locator('#asm-prev-bottom').click();assert.deepEqual(await widget.locator('.rps-card-name').allTextContents(),firstPage);
   }
   if(process.env.RPS_SCREENSHOT_DIR && width===390){
    await widget.locator('img').evaluateAll(imgs=>Promise.all(imgs.map(img=>img.decode())));
    await widget.screenshot({path:path.join(process.env.RPS_SCREENSHOT_DIR,header?'Adoptable-Mobile-With-Heading.png':'Adoptable-Mobile-Compact.png')});
   }
  }
 }
 await page.setViewportSize({width:390,height:844});await page.setContent(html(true,true,false));
 assert.equal(await page.locator('.rps-animal-card').count(),6,'Fit disabled preserves configured rows');
 // The staging page has a narrow theme container, favourites and a view selector.
 for (const [width,height] of [[390,844],[390,740],[375,667],[320,568],[844,390]]) {
   for (const header of [false,true]){
    await page.setViewportSize({width,height});await page.setContent(html(header,true,true,true));
    const widget=page.locator('#asm-adoptables-widget');
    const metrics=await widget.evaluate(el=>({
      scroll:el.scrollHeight,client:el.clientHeight,count:el.querySelectorAll('.rps-animal-card').length,
      photos:[...el.querySelectorAll('.rps-card-media img')].map(img=>Math.round(img.getBoundingClientRect().height)),
      nav:el.querySelector('#asm-next-bottom').getBoundingClientRect().bottom,
      fav:el.querySelector('.asm-fav-toggle').getBoundingClientRect().height,
      metaPadding: getComputedStyle(el.querySelector('.rps-card-meta')).paddingBottom,
      metaRight: getComputedStyle(el.querySelector('.rps-card-details')).paddingRight,
      controlRows:[...el.querySelector('.rps-gallery-controls').children].map(c=>Math.round(c.getBoundingClientRect().top))
    }));
    console.log('STAGING SETTINGS',width,height,header,metrics);
    assert(metrics.scroll<=metrics.client+2,'Staging settings must not scroll');
    assert(metrics.nav<=height+1,'Pagination must stay in the visible widget');
    assert(metrics.photos.every(h=>h>=64),'Cats must not turn into tiny photo strips');
    assert(metrics.fav>=44,'Favourite remains usable');
    assert.equal(metrics.metaPadding,'0px','WordPress theme paragraph padding must not stretch the cards');
    const initialNames=await widget.locator('.rps-card-name').allTextContents();
    if(await widget.locator('#asm-next-bottom').isEnabled()){
      await widget.locator('#asm-next-bottom').click();const nextNames=await widget.locator('.rps-card-name').allTextContents();
      assert(!nextNames.some(name=>initialNames.includes(name)),'Responsive pagination must not repeat cats');
      await widget.locator('#asm-prev-bottom').click();assert.deepEqual(await widget.locator('.rps-card-name').allTextContents(),initialNames);
    }
    if(width===390 && height===844 && !header) {
      assert.equal(metrics.count,6,'Six cats must fit a typical phone with actual saved extras');
      assert.equal(metrics.controlRows[0],metrics.controlRows[1],'Filters and view switch share one row');
    }
   }
 }
 await page.setViewportSize({width:390,height:844});await page.setContent(html(false,true,true,true,false));
 assert.equal(await page.locator('.rps-card-breed').count(),0,'The breed visibility setting overrides a previously saved card layout');
 assert.equal(await page.locator('.asm-fav-toggle').count(),6,'Hiding breed preserves favourites');
 assert.deepEqual(errors,[]);
 }finally{await browser.close()}
})().catch(e=>{console.error(e);process.exitCode=1});
