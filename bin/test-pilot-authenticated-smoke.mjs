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
  await mkdir('build/logs/customer-branding',{recursive:true});
  const expectedBrandSrc='data:image/png;base64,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';
  async function captureBrand(name,width,height) {
    await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<700});
    await sleep(350);
    const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
    await writeFile('build/logs/customer-branding/'+name+'.png',Buffer.from(shot.data,'base64'));
  }
  for(const locale of ['fr','en']){
    await command('Emulation.clearDeviceMetricsOverride');
    await command('Page.navigate',{url:base+'/locale/'+locale});
    await eventually('Public login locale '+locale,()=>evaluate('location.pathname==="/login" && document.readyState==="complete" && document.documentElement.lang.toLowerCase().startsWith('+JSON.stringify(locale)+')'));
    await openPage('/login','form input[autocomplete="username"]');
    await captureBrand('login-'+locale+'-1440',1440,900);
    await captureBrand('login-'+locale+'-390',390,844);
    const title=await evaluate('document.title');
    assert.ok(title.includes("ZFacture")&&!title.includes("SolidInvoice"),'Customer login title must use ZFacture: '+title);
    const logoSrc=await evaluate('document.querySelector("img.navbar-brand-image").getAttribute("src")');
    assert.equal(logoSrc,expectedBrandSrc,'Customer login default monogram');
    assert.ok(await evaluate('document.querySelector(".h1").textContent.includes("ZFacture")'),'Customer login wordmark');
    console.log('Customer login '+locale+' exact ZFacture brand verified.');
  }
  await command('Emulation.clearDeviceMetricsOverride');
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
  for(const locale of ['fr','en']){
    await command('Emulation.clearDeviceMetricsOverride');
    await openPage('/dashboard','.dashboard-page');
    const selector='.si-locale-switcher a[hreflang="'+locale+'-CA"]';
    await evaluate('document.querySelector('+JSON.stringify(selector)+').click(); true');
    await sleep(700);
    await eventually('Merchant dashboard locale '+locale,()=>evaluate('location.pathname==="/dashboard" && document.readyState==="complete" && document.documentElement.lang.toLowerCase().startsWith('+JSON.stringify(locale)+')'));
    await openPage('/dashboard','.dashboard-page');
    const dashboardTitle=await evaluate('document.title');
    assert.ok(dashboardTitle.includes("ZFacture")&&!dashboardTitle.includes("SolidInvoice"),'Customer dashboard title: '+dashboardTitle);
    const logo=await evaluate('document.querySelector(".navbar-vertical .navbar-brand img.navbar-brand-image").getAttribute("src")');
    assert.equal(logo,expectedBrandSrc,'Customer sidebar fallback monogram');
    assert.ok(await evaluate('document.querySelector(".navbar-vertical .navbar-brand").textContent.includes("Synthetic Icon Smoke")'),'Actual merchant name must remain');
    await captureBrand('dashboard-'+locale+'-1440',1440,900);
    await captureBrand('dashboard-'+locale+'-390',390,844);
    await evaluate('document.querySelector("[data-bs-target=\\\"#onboardingOffcanvas\\\"]").click();true');
    await eventually('Brand checklist opens '+locale,()=>evaluate('!!document.querySelector("#onboardingOffcanvas.show")'));
    const expected=locale==='fr'?'Bien démarrer avec ZFacture':'Get Started with ZFacture';
    assert.equal(await evaluate('document.querySelector("#onboardingOffcanvasLabel").textContent.trim()'),expected);
    await captureBrand('checklist-'+locale+'-390',390,844);
    await evaluate('document.querySelector("#onboardingOffcanvas [data-bs-dismiss=offcanvas]").click();true');
    await eventually('Checklist closes '+locale,()=>evaluate('!document.querySelector("#onboardingOffcanvas.show")'));
    console.log('Customer dashboard '+locale+' real merchant name, default monogram and localized checklist verified.');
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
