// Production image smoke: use the actual synthetic installer login and company form.
// Only the disposable pilot-db container is updated to simulate annual activation.
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { mkdtemp, readFile, rm, stat, mkdir, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

assert.equal(process.env.GITHUB_ACTIONS, 'true', 'Disposable CI only');
const password = process.env.ADMIN_PASSWORD;
assert.ok(password && password.length >= 24, 'Missing disposable installer password');
const base = 'http://127.0.0.1:8765';
const admin = 'pilot-admin@example.invalid';
const company = 'Synthetic Icon Smoke';
const sleep = ms => new Promise(r => setTimeout(r, ms));
let folder, chrome, ws, logoFolder;
async function eventually(label, fn, timeout = 30000) {
  const deadline = Date.now() + timeout;
  let last;
  while (Date.now() < deadline) {
    try { const result = await fn(); if (result) return result; } catch (err) { last = err.message; }
    await sleep(150);
  }
  throw new Error(label + ' timed out' + (last ? ': ' + last : ''));
}
try {
  for (let attempt = 1; attempt <= 2; attempt++) {
    try {
      folder = await mkdtemp(join(tmpdir(), 'pilot-authenticated-'));
      chrome = spawn(process.env.CHROME_BIN || 'google-chrome', ['--headless','--no-sandbox','--disable-dev-shm-usage','--disable-gpu','--disable-background-networking','--no-first-run','--remote-debugging-port=0','--user-data-dir=' + folder,'about:blank'], {stdio:'ignore'});
      const port = await eventually('Chrome startup', async () => (await readFile(join(folder,'DevToolsActivePort'),'utf8')).split('\n')[0]);
      const target = await eventually('Chrome page', async () => (await (await fetch('http://127.0.0.1:' + port + '/json/list',{signal:AbortSignal.timeout(5000)})).json()).find(x => x.type === 'page'));
      ws = new WebSocket(target.webSocketDebuggerUrl);
      await new Promise((ok,fail) => {
        const timer = setTimeout(() => fail(new Error('DevTools socket timeout')),15000);
        ws.addEventListener('open',() => {clearTimeout(timer);ok();},{once:true});
        ws.addEventListener('error',() => {clearTimeout(timer);fail(new Error('DevTools socket error'));},{once:true});
      });
      break;
    } catch (error) {
      try { ws?.close(); } catch {}
      chrome?.kill(); await sleep(300);
      if (folder) await rm(folder,{recursive:true,force:true});
      if (attempt === 2) throw error;
    }
  }
  let id = 0;
  const pending = new Map();
  ws.addEventListener('message', e => {
    const r = JSON.parse(e.data); if (!pending.has(r.id)) return;
    const [ok,fail,timer] = pending.get(r.id); clearTimeout(timer); pending.delete(r.id);
    if (r.error) fail(new Error(r.error.message)); else ok(r.result);
  });
  const command = (method,params={}) => new Promise((ok,fail) => {
    const current=++id;
    const timer=setTimeout(()=>{pending.delete(current);fail(new Error('CDP timeout: '+method));},10000);
    pending.set(current,[ok,fail,timer]);ws.send(JSON.stringify({id:current,method,params}));
  });
  const evaluate = async expression => {
    const r=await command('Runtime.evaluate',{expression,returnByValue:true});
    if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text);
    return r.result.value;
  };

  await command('Page.enable');
  await command('Network.enable');
  const documentStatuses = new Map();
  ws.addEventListener('message', event => {
    const msg = JSON.parse(event.data);
    if (msg.method !== 'Network.responseReceived' || msg.params.type !== 'Document') return;
    const response = msg.params.response;
    const path = new URL(response.url).pathname;
    documentStatuses.set(path, response.status);
  });
  async function openPage(path, selector) {
    documentStatuses.delete(path);
    await command('Page.navigate', {url: base + path});
    await eventually('page ready: '+path, () => evaluate('document.readyState === "complete" && location.pathname === '+JSON.stringify(path)));
    await eventually('document status: '+path, async () => documentStatuses.get(path));
    assert.equal(documentStatuses.get(path),200,'Unexpected production HTTP status for '+path);
    assert.equal(await evaluate('!!document.querySelector('+JSON.stringify(selector)+')'),true,'Expected authenticated markup for '+path);
  }

  const shotDir='build/branding-smoke';
  await mkdir(shotDir,{recursive:true});
  async function checkBrand(path, expectedStatus, locale, width, capture=true) {
    await command('Emulation.setDeviceMetricsOverride',{width,height:width<768?844:900,deviceScaleFactor:1,mobile:false});
    documentStatuses.clear();
    await command('Page.navigate',{url:base+path});
    await eventually('brand screen '+path+' '+locale,()=>evaluate('document.readyState==="complete" && location.pathname.replace(/\\/$/,"")==='+JSON.stringify(path.split('?')[0].replace(/\/$/,""))));
    const destination=await evaluate('location.pathname');
    await eventually('brand response status',()=>documentStatuses.get(destination));
    assert.equal(documentStatuses.get(destination),expectedStatus,'HTTP '+path);
    const audit=await evaluate(`({title:document.title,lang:document.documentElement.lang,body:document.body.innerText,attrs:[...document.querySelectorAll('[title],[aria-label],[placeholder],[alt]')].map(e=>['title','aria-label','placeholder','alt'].map(a=>e.getAttribute(a)||'').join(' ')).join(' '),links:[...document.querySelectorAll('a[href]')].map(a=>a.getAttribute('href')),icons:[...document.querySelectorAll('link[rel*=icon]')].map(a=>a.getAttribute('href')),overflow:document.documentElement.scrollWidth>innerWidth+2,background:document.querySelector('.page')?getComputedStyle(document.querySelector('.page')).backgroundImage:'',edition:document.documentElement.dataset.zfactureEdition,ink:getComputedStyle(document.body).getPropertyValue('--tblr-text-primary').trim(),canvas:getComputedStyle(document.body).getPropertyValue('--tblr-body-bg').trim(),accent:getComputedStyle(document.body).getPropertyValue('--tblr-primary').trim(),pageBg:getComputedStyle(document.body).backgroundColor,primary:document.querySelector('.btn-primary')?getComputedStyle(document.querySelector('.btn-primary')).backgroundColor:'',sidebar:document.querySelector('.navbar-vertical')?getComputedStyle(document.querySelector('.navbar-vertical')).backgroundColor:'',offenders:[...document.querySelectorAll('body *')].filter(e=>e.getBoundingClientRect().right>innerWidth+4&&getComputedStyle(e).position!=='fixed').map(e=>({tag:e.tagName,cls:String(e.className).slice(0,80),right:Math.round(e.getBoundingClientRect().right),width:Math.round(e.getBoundingClientRect().width)})).slice(0,15)})`);
    if(path==='/brand-not-found') assert.ok(['fr','en'].includes(audit.lang.slice(0,2)),'Error page has a supported locale');
    else assert.equal(audit.lang.slice(0,2),locale,'Locale '+path);
    assert.doesNotMatch(audit.title+' '+audit.body+' '+audit.attrs,/SolidInvoice|SolidWorx|Julian Zett|Unsplash/i,'Old customer-visible wording on '+path);
    assert.equal(audit.links.some(u=>u.includes('solidinvoice.co')||u.includes('solidinvoice.app')),false,'Old external link on '+path);
    if (audit.icons.length) assert.ok(audit.icons.every(u=>u.includes('zfacture-icon.png')),'Old favicon on '+path);
    assert.equal(audit.edition,'customer','Missing customer edition marker '+path);
    assert.equal(audit.ink.toLowerCase(),'#152238','Missing premium ink token '+path);
    assert.equal(audit.canvas.toLowerCase(),'#f5f3ef','Missing warm canvas token '+path);
    assert.equal(audit.accent.toLowerCase(),'#205d55','Missing teal accent token '+path);
    assert.equal(audit.pageBg,'rgb(245, 243, 239)','Warm shell not rendered '+path);
    if(audit.sidebar) assert.equal(audit.sidebar,'rgb(245, 243, 239)','Sidebar appearance inconsistent '+path);
    if(audit.primary) assert.equal(audit.primary,'rgb(32, 93, 85)','Primary button not teal '+path);
    if(audit.overflow) { console.log('OVERFLOW DETAILS',path,locale,width,JSON.stringify(audit.offenders)); console.log('TABLE CONTAINMENT', await evaluate('(()=>{let e=document.querySelector(".datagrid-table");const a=[];while(e){const r=e.getBoundingClientRect(),s=getComputedStyle(e);a.push({tag:e.tagName,cls:String(e.className).slice(0,100),width:r.width,left:r.left,right:r.right,scroll:e.scrollWidth,overflow:s.overflowX,display:s.display,min:s.minWidth,max:s.maxWidth,contain:s.contain});e=e.parentElement}return a})()')); }
    assert.equal(audit.overflow,false,'Document overflow '+path+' '+locale+' '+width);
    if(path==='/login') {
      assert.ok(audit.background.includes('gradient')&&!audit.background.includes('login.webp'),'Expected original image-free login background: '+audit.background);
      assert.match(audit.title,/ZFacture/);
    }
    if(capture) {
      const png=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
      await writeFile(join(shotDir,path.replace(/[^a-z0-9]+/gi,'-')+'-'+locale+'-'+width+'.png'),Buffer.from(png.data,'base64'));
    }
    console.log('Brand screen OK',path,locale,width, 'overflow='+audit.overflow);
  }
  async function selectLocale(locale) {
    await openPage('/login','form input[autocomplete="username"]');
    await evaluate('setTimeout(()=>document.querySelector("a[href=\\\"/locale/'+locale+'\\\"]").click(),50);true');
    await eventually('locale '+locale,()=>evaluate('document.readyState==="complete" && document.documentElement.lang.startsWith('+JSON.stringify(locale)+')'));
  }
  for(const locale of ['fr','en']) {
    await selectLocale(locale);
    for(const width of [320,390,1280]) {
      for(const path of ['/login','/signup','/signup/verify','/forgot-password','/brand-not-found']) {
        await checkBrand(path,path==='/brand-not-found'?404:200,locale,width,width!==320);
      }
    }
  }
  await command('Emulation.clearDeviceMetricsOverride');

  // Explicit static asset check, not only the rel=icon link.
  const icon=await fetch(base+'/zfacture-icon.png');
  assert.equal(icon.status,200);assert.ok((icon.headers.get('content-type')||'').includes('image/png'));assert.ok(Buffer.from(await icon.arrayBuffer()).subarray(0,8).equals(Buffer.from([137,80,78,71,13,10,26,10])));
  await openPage('/login','form input[autocomplete="username"]');
  // Let the real stateless-CSRF Stimulus controller attach before submitting.
  await sleep(400);
  await evaluate('(() => {const form=document.querySelector("form input[autocomplete=username]").form;form.querySelector("input[autocomplete=username]").value='+JSON.stringify(admin)+';form.querySelector("input[autocomplete=current-password]").value='+JSON.stringify(password)+';setTimeout(()=>form.querySelector("button[type=submit]").click(),50);return true;})()');
  await eventually('actual login form redirect', () => evaluate('document.readyState === "complete" && location.pathname !== "/login" && location.pathname !== "/login_check"'));
  await openPage('/create-company','input[name="company[name]"]');
  await sleep(400);
  await evaluate('(() => {const field=document.querySelector("input[name=\\"company[name]\\"]");field.value='+JSON.stringify(company)+';setTimeout(()=>field.form.querySelector("button[type=submit]").click(),50);return true;})()');
  // The freshly created company is deliberately Pending in an actual installation.
  // Wait for the committed row, then activate only this disposable synthetic tenant.
  await eventually('synthetic company creation', async () => {
    const result=spawnSync('docker',['exec','pilot-db','psql','-U','solidinvoice','-d','solidinvoice','-Atq','-c',"SELECT count(*) FROM companies c JOIN user_company uc ON uc.company_id=c.id JOIN users u ON u.id=uc.user_id WHERE c.name='Synthetic Icon Smoke' AND u.email='pilot-admin@example.invalid'"],{encoding:'utf8'});
    return result.status===0 && result.stdout.trim()==='1';
  });
  const activate=spawnSync('docker',['exec','pilot-db','psql','-U','solidinvoice','-d','solidinvoice','-v','ON_ERROR_STOP=1','-Atq','-c',"UPDATE companies c SET access_status='active', access_activated_at=now(), access_expires_at=now()+interval '1 year' WHERE c.name='Synthetic Icon Smoke' AND EXISTS (SELECT 1 FROM user_company uc JOIN users u ON u.id=uc.user_id WHERE uc.company_id=c.id AND u.email='pilot-admin@example.invalid') RETURNING c.id"],{encoding:'utf8'});
  assert.equal(activate.status,0,'Disposable activation failed');
  assert.match(activate.stdout.trim(),/^[a-f0-9-]{36}$/i,'Expected exactly one synthetic company activation');
  await openPage('/dashboard','a[href="/storefront"]');
  assert.equal(await evaluate('!!document.querySelector(\'a[href="/storefront/requests"]\')'),true,'Requests sidebar link missing');

  for (const locale of ['fr','en']) {
    await command('Page.navigate',{url:base+'/locale/'+locale});
    await eventually('authenticated locale '+locale,()=>evaluate('document.readyState==="complete" && document.documentElement.lang.startsWith('+JSON.stringify(locale)+')'));
    for(const width of [320,390,1280]) for(const path of ['/dashboard','/clients/','/clients/add','/quotes/','/invoices/','/invoices/recurring','/invoices/create','/invoices/recurring/create','/quotes/create','/payments/','/payments/methods','/products','/products/add','/expenses','/expenses/add','/reports','/settings','/settings/automation','/profile','/profile/edit','/profile/change-password','/profile/exports','/profile/2fa','/storefront','/storefront/requests']) {
      await checkBrand(path,200,locale,width,width===1280||width===390);
    }
  }
  await command('Emulation.clearDeviceMetricsOverride');

  await openPage('/storefront','input[name="slug"]');
  // Exercise a genuine >2 MiB multipart upload through the production PHP
  // limits and the existing authenticated merchant form. Keep shop private.
  const runtime = spawnSync('docker',['exec','pilot-app','php','-r','echo ini_get("upload_max_filesize")," ",ini_get("post_max_size")," ",(int)(function_exists("imagewebp") && function_exists("imagecreatefromwebp") && function_exists("imagejpeg") && function_exists("imagepng") && function_exists("exif_read_data"));'],{encoding:'utf8'});
  assert.equal(runtime.status,0);
  assert.equal(runtime.stdout.trim(),'8M 9M 1','Production upload limits or raster support missing');
  logoFolder = await mkdtemp(join(tmpdir(),'pilot-logo-upload-'));
  const logoPath = join(logoFolder,'synthetic-logo.png');
  const generated = spawnSync('docker',['exec','pilot-app','php','-r','$im=imagecreatetruecolor(1600,900);imagealphablending($im,false);imagesavealpha($im,true);$state=8127;for($y=0;$y<900;++$y){for($x=0;$x<1600;++$x){$state=($state*1664525+1013904223)&0xffffffff;$c=($state>>8)&0xffffff;if($x<100&&$y<100){$c|=127<<24;}imagesetpixel($im,$x,$y,$c);}}imagepng($im,"/tmp/zfacture-smoke-logo.png",3);'],{encoding:'utf8'});
  assert.equal(generated.status,0,'Could not generate disposable image');
  const copied = spawnSync('docker',['cp','pilot-app:/tmp/zfacture-smoke-logo.png',logoPath],{encoding:'utf8'});
  assert.equal(copied.status,0);
  const originalSize = (await stat(logoPath)).size;
  assert.ok(originalSize>2*1024*1024 && originalSize<=8*1024*1024,'Ensure upload exceeds old PHP default');
  await command('DOM.enable');
  const doc = await command('DOM.getDocument');
  const input = await command('DOM.querySelector',{nodeId:doc.root.nodeId,selector:'input[name="logo"]'});
  assert.ok(input.nodeId,'Logo file field missing');
  await command('DOM.setFileInputFiles',{nodeId:input.nodeId,files:[logoPath]});
  await evaluate('(() => {const slug=document.querySelector("input[name=slug]");slug.value="synthetic-icon-smoke";const form=slug.form;form.querySelector("select[name=mode]").value="services";form.querySelector("input[name=enabled]").checked=false;setTimeout(()=>form.querySelector("button[type=submit]").click(),50);return true;})()');
  await eventually('actual logo upload saved',()=>evaluate('document.readyState==="complete" && location.pathname==="/storefront" && location.search.includes("saved=1") && !!document.querySelector("form img")'));
  const normalized = await evaluate('(() => {const img=document.querySelector("form img");return {bytes:atob(img.getAttribute("src").split(",")[1]).length,width:img.naturalWidth,height:img.naturalHeight};})()');
  assert.ok(normalized.bytes<=256*1024 && normalized.width<=768 && normalized.height<=768);
  assert.ok(Math.abs(normalized.width/normalized.height-1600/900)<0.02);
  await openPage('/storefront','img[src^="data:image/"]');
  assert.equal(await evaluate('document.querySelector("input[name=enabled]").checked'),false,'Private status must stay disabled');
  console.log('Production image: actual >2 MiB logo upload normalized within 256 KiB/768px, aspect preserved, private storefront unchanged.');

  await openPage('/storefront/requests','a[href="/storefront"]');
  console.log('Production image: real authenticated login, dashboard 200, storefront settings 200, request inbox 200.');
} finally {
  ws?.close();chrome?.kill();await sleep(300);
  if(folder) await rm(folder,{recursive:true,force:true});
  if(logoFolder) await rm(logoFolder,{recursive:true,force:true});
}
