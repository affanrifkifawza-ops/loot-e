const {chromium}=require(process.env.PLAYWRIGHT_PATH || 'playwright');
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const base=process.env.LOOT_TEST_URL || 'http://localhost/loot-e/';
if(!['localhost','127.0.0.1'].includes(new URL(base).hostname))throw Error('Gunakan server uji lokal.');
const out=fs.mkdtempSync(path.join(require('node:os').tmpdir(),'loote-qa-'));
fs.mkdirSync(out,{recursive:true});console.log('Screenshots',out);
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.EDGE_BIN,headless:true});
 const ctx=await browser.newContext({viewport:{width:1440,height:980},locale:'id-ID'});
 const p=await ctx.newPage(),el=s=>p.locator(s),errs=[],failed=new Set();p.setDefaultTimeout(8000);
 p.on('response',r=>{if(r.status()>=400 && r.url().startsWith(base))failed.add('HTTP '+r.status()+' '+new URL(r.url()).pathname);});
 p.on('pageerror',e=>errs.push(e.message));p.on('requestfailed',r=>{if(r.failure()?.errorText!=='net::ERR_ABORTED')failed.add(new URL(r.url()).hostname+' '+r.failure()?.errorText);});
 const shot=async n=>{await p.screenshot({path:path.join(out,n+'.png')});};
 try{
  const api=new URL('pc-checker/cart-action.php',base).href;
  assert.equal((await ctx.request.post(api,{data:{action:'read'}})).status(),401);
  const login=await ctx.request.post(new URL('login.php',base).href,{form:{email:process.env.LOOTE_QA_EMAIL,password:process.env.LOOTE_QA_PASSWORD},maxRedirects:0});
  assert.equal(login.status(),302);
  await p.goto(base+'index.php',{waitUntil:'domcontentloaded'});
  await el('[data-go="2"]').click();await p.waitForTimeout(480);
  const hero=p.getByRole('link',{name:'Cek Bottleneck Sekarang'});await hero.scrollIntoViewIfNeeded();await shot('01-hero');await hero.click();
  await p.waitForURL('**/pc-checker.php');await p.waitForFunction(()=>document.querySelector('#summary')?.dataset.status);
  const neutral=async(empty)=>{
   assert.equal(await el('.toggle[aria-expanded="true"], [data-layer].is-active').count(),0);
   assert.equal(await el('#pc-callout').isVisible(),false);
   if(empty){
    assert.equal(await el('#progress-label').innerText(),'0 dari 8');
    assert.equal(await el('[data-layer].is-selected').count(),0);
    assert.equal((await el('#total').innerText()).replace(/\s/g,''),'Rp0');
   }
  };
  await neutral(true);
  const scope=await el('main.checker').getAttribute('data-storage-scope');
  const read=async()=>{const r=await ctx.request.post(api,{headers:{'X-Checker-Scope':scope},data:{action:'read'}});assert.equal(r.status(),200);return r.json();};
  const cart=await read();const listing=Object.keys(cart.listings).find(id=>cart.listings[id].category==='ram');console.log('Kategori aktual:',Object.values(cart.listings).map(x=>x.category));
  assert.equal((await ctx.request.post(api,{headers:{'X-Checker-Scope':'different-session'},data:{action:'read'}})).status(),409);
  assert.equal((await ctx.request.post(api,{headers:{'X-Checker-Scope':scope},data:{action:'apply'}})).status(),422);
  assert.equal(await el('#add-cart').count(),0);assert.equal(await el('#navbar-profile-toggle').innerText().then(t=>t.includes('Halo,')),false);
  assert.equal(await p.title(),'Loot-E Anti-Bottleneck');assert.equal(await el('link[rel=icon]').count(),0);
  await el('#navbar-notif-toggle').click();assert.ok(await el('#navbar-notif-menu').isVisible());await p.keyboard.press('Escape');
  const tip=el('#loote-nav-tip'),cpu=el('nav [data-nav-tip="Anti-Bottleneck"]');
  assert.equal(await cpu.innerText(),'');assert.equal(await cpu.getAttribute('aria-current'),'page');
  await p.mouse.move(0,0);
  for(const label of ['Notifikasi','Keranjang','Profil Saya','Anti-Bottleneck']){
   const control=el('[data-nav-tip="'+label+'"]'),box=await control.boundingBox();await control.hover();await p.waitForTimeout(500);
   assert.equal(await tip.getAttribute('aria-hidden'),'false');assert.equal(await tip.innerText(),label);assert.deepEqual(await control.boundingBox(),box);
  }
  await shot('02-navbar-tooltip');await tip.hover();assert.equal(await tip.getAttribute('aria-hidden'),'false');await p.keyboard.press('Escape');assert.equal(await tip.getAttribute('aria-hidden'),'true');
  await el('#navbar-profile-toggle').click();assert.ok(await el('#navbar-profile-menu').isVisible());await p.keyboard.press('Escape');
  await p.mouse.move(0,0);await cpu.focus();await p.keyboard.press('Tab');await p.keyboard.press('Shift+Tab');
  await p.waitForTimeout(450);assert.equal(await tip.innerText(),'Anti-Bottleneck');assert.equal(await tip.getAttribute('aria-hidden'),'false');
  await p.emulateMedia({reducedMotion:'reduce'});assert.equal(await tip.evaluate(e=>getComputedStyle(e).transitionDuration),'0s');await p.emulateMedia({reducedMotion:'no-preference'});
  await cpu.click();await p.waitForFunction(()=>document.querySelector('#summary')?.dataset.status);
  await neutral(true);await p.reload();await p.waitForFunction(()=>document.querySelector('#summary')?.dataset.status);await neutral(true);
  for(const key of ['cpu','board','gpu','ram','cooler','psu','storage','case']){
   const toggle=el('#toggle-'+key);await toggle.hover();
   if(await toggle.getAttribute('aria-expanded')!=='true')await toggle.click();
   await el('#content-'+key+' [data-action=pick-cart]').click();await el('#picker [data-action=owned-instead]').waitFor();
   const owned=el('#picker [data-action=owned-instead]');
   await owned.hover();await p.waitForTimeout(240);
   assert.equal(await owned.evaluate(b=>new DOMMatrix(getComputedStyle(b).transform).a),1.01);
   assert.equal(await owned.evaluate(b=>new DOMMatrix(getComputedStyle(b,'::before').transform).a),1);
   assert.ok(await owned.evaluate(b=>b.offsetWidth>=b.parentElement.clientWidth-1));
   if(!Object.values(cart.listings).some(item=>item.category===key)){
    assert.equal(await el('#part-search').count(),0);await shot('empty-'+key);
    const name=await toggle.locator('.part-name').evaluate(e=>e.firstChild.textContent.trim());
    const link=el('#picker a');assert.equal(await link.count(),1);
    await link.hover();await p.waitForTimeout(240);
    const scale=()=>link.evaluate(b=>new DOMMatrix(getComputedStyle(b).transform).a);
    assert.equal(await scale(),1.03);await p.mouse.down();await p.waitForTimeout(240);assert.equal(await scale(),.98);
    await p.mouse.move(0,0);await p.mouse.up();await p.waitForTimeout(240);assert.equal(await scale(),1);
    assert.ok(await el('#dialog-body').evaluate(b=>b.scrollWidth<=b.clientWidth));

    assert.equal(await link.innerText(),'Cari '+name+' di Loot-E');
    assert.equal(await el('#picker #result-count,#picker #demo-note').count(),0);
    assert.ok(!(await el('#picker').innerText()).includes('Kembali ke Keranjang'));
    const dest=new URL(await link.getAttribute('href'),base);assert.equal(dest.pathname,new URL('search.php',base).pathname);
    assert.ok(dest.searchParams.get('q')===name || dest.searchParams.get('kategori')===({cpu:'2',gpu:'1',ram:'3'})[key]);
    assert.equal((await ctx.request.get(new URL(await link.getAttribute('href'),base).href)).status(),200);
   }else{
    await el('#part-search').fill('xxxyyyzzz');assert.match(await el('#choices').innerText(),/Tidak ada produk/);await el('#part-search').fill('');
   }
   assert.deepEqual(await el('#choices button').evaluateAll(bs=>bs.map(b=>b.dataset.id).sort()),Object.keys(cart.listings).filter(id=>cart.listings[id].category===key).sort());
   if(key==='ram')await shot('03-selector-ram');await p.keyboard.press('Escape');
  }
  if(listing){
  await el('#toggle-ram').click();await el('#content-ram [data-action=pick-cart]').click();
  await el('#choices [data-id="'+listing+'"]').click();await el('#picker').waitFor({state:'hidden'});
  assert.equal(await el('#progress-label').innerText(),'1 dari 8');
  await el('#content-ram [data-action=remove]').click();await p.waitForFunction(()=>document.querySelector('#progress-label').textContent==='0 dari 8');
  await el('#import').click();await el('#cart-'+listing).check();await el('[data-action=import-confirm]').click();await el('#picker').waitFor({state:'hidden'});
  }else{
   await el('#toggle-ram').click();await el('#content-ram [data-action=owned]').click();await el('[name=name]').fill('RAM pribadi');await el('[name=ddr]').selectOption('DDR4');await el('#owned-form .primary').click();await el('#picker').waitFor({state:'hidden'});
  }
  await el('#toggle-board').click();await el('#content-board [data-action=owned]').click();
  const close=el('#picker .dialog-head button'),header=await close.boundingBox(),offset=await p.evaluate(()=>window.scrollY);
  await el('#dialog-body').evaluate(e=>{e.scrollTop=e.scrollHeight;});assert.deepEqual(await close.boundingBox(),header);
  await p.mouse.move(2,2);await p.mouse.wheel(0,500);await p.waitForTimeout(180);assert.equal(await p.evaluate(()=>window.scrollY),offset);
  await p.mouse.click(2,2);await el('#picker').waitFor({state:'hidden'});await el('#content-board [data-action=owned]').click();await el('[name=name]').fill('Board pribadi DDR3');
  await p.keyboard.press('Escape');await el('.discard-dialog').getByRole('button',{name:'Lanjut edit'}).click();
  await el('[name=ddr]').selectOption('DDR3');await el('#owned-form .primary').click();await el('#picker').waitFor({state:'hidden'});
  assert.equal(await el('#progress-label').innerText(),'2 dari 8');assert.match(await el('#parts').innerText(),/konflik/i);
  await p.evaluate(()=>scrollTo(0,0));await shot('04-rakitan-campuran');
  assert.ok((await el('#total').innerText()).replace(/[^0-9]/g,'')==String(listing ? cart.listings[listing].price : 0));
  for (const [key,query] of [['cpu','Ryzen'],['gpu','RX 580'],['psu','Corsair']]){
   await el('#toggle-'+key).click();await el('#content-'+key+' [data-action=owned]').click();
   await el('[name=name]').fill(query);
   await el('#model-hints [data-ref]').first().click();await el('#owned-form .primary').click();await el('#picker').waitFor({state:'hidden'});
  }
  await el('#analyse').click();assert.ok(await el('#power-results').isVisible() && await el('#gaming-results').isVisible());await el('#report').scrollIntoViewIfNeeded();await shot('05-analisis');
  await el('body > footer').scrollIntoViewIfNeeded();await shot('06-footer');
  await el('#return-cart').click();await p.waitForURL('**/cart.php');await shot('07-keranjang');assert.deepEqual(await read(),cart);
  await p.goto(base+'pc-checker.php');await p.waitForFunction(()=>document.querySelector('#progress-label')?.textContent==='5 dari 8');
  await p.reload();await p.waitForFunction(()=>document.querySelector('#progress-label')?.textContent==='5 dari 8');await neutral(false);assert.ok(await el('[data-layer=ram].is-selected').count());
  await p.setViewportSize({width:390,height:844});assert.ok(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));await shot('08-mobile');
  if(await el('#toggle-ram').getAttribute('aria-expanded')!=='true')await el('#toggle-ram').click();await el('#content-ram [data-action=remove]').click();await p.waitForFunction(()=>document.querySelector('#progress-label')?.textContent==='4 dari 8');
  assert.deepEqual(await read(),cart);
  await el('#reset').click();await el('[data-action=confirm-reset]').click();await el('#picker').waitFor({state:'hidden'});assert.deepEqual(await read(),cart);
  await neutral(true);await p.reload();await p.waitForFunction(()=>document.querySelector('#summary')?.dataset.status);await neutral(true);
  const touch=await browser.newContext({viewport:{width:390,height:844},hasTouch:true,isMobile:true,storageState:await ctx.storageState()});
  try{const phone=await touch.newPage();await phone.goto(base+'cart.php');await phone.locator('nav [data-nav-tip="Anti-Bottleneck"]').tap();await phone.waitForURL('**/pc-checker.php');await phone.locator('#navbar-profile-toggle').tap();assert.ok(await phone.locator('#navbar-profile-menu').isVisible());}finally{await touch.close();}
  await ctx.request.get(base+'auth.php?action=logout');
  assert.equal((await ctx.request.post(api,{headers:{'X-Checker-Scope':scope},data:{action:'read'}})).status(),401);
  assert.equal(await p.locator('img').evaluateAll(images=>images.filter(i=>i.complete && i.naturalWidth===0).length),0);
  assert.deepEqual(errs,[]);assert.deepEqual([...failed],[]);
  console.log(listing?'PASS impor RAM aktual':'SKIP impor RAM aktual: RAM tidak tersedia');
  console.log('PASS login, guest, stale scope, cart read-only, CTA, navbar, hover, tooltip, Escape, profile, eight selectors, manual, conflict, persistence, mobile, reset');
 } finally {console.log('Browser errors',JSON.stringify(errs),'network',JSON.stringify([...failed]));await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
