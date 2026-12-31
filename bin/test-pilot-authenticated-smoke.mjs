// Production image smoke: use the actual synthetic installer login and company form.
// Only the disposable pilot-db container is updated to simulate annual activation.
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { mkdtemp, readFile, rm, stat } from 'node:fs/promises';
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
  // Exercise the actual owner-only form against the disposable PostgreSQL row.
  // Browser submits normal same-origin HTML forms including CSRF and revision.
  function entitlement() {
    const result = spawnSync('docker',['exec','pilot-db','psql','-U','solidinvoice','-d','solidinvoice','-Atq','-c',"SELECT access_status || '|' || COALESCE(access_payment_reference,'') || '|' || COALESCE(EXTRACT(EPOCH FROM access_expires_at)::bigint::text,'') FROM companies WHERE name='Synthetic Icon Smoke'"],{encoding:'utf8'});
    assert.equal(result.status,0);
    return result.stdout.trim().split('|');
  }
  async function ownerAction(action, reference='') {
    await openPage('/platform/access','form[action^="/platform/access/"] input[name="revision"]');
    await sleep(250);
    const result = await evaluate('(() => {const forms=[...document.querySelectorAll("form[action^=\\"/platform/access/\\"]")];const form=forms.find(f=>f.closest("tr")?.textContent.includes("Synthetic Icon Smoke")) || forms.find(f=>f.parentElement.textContent.includes("Synthetic Icon Smoke"));if(!form)return false;form.querySelector("input[name=payment_reference]").value='+JSON.stringify(reference)+';form.querySelector("input[name=confirmed]").checked=true;const action=document.createElement("input");action.type="hidden";action.name="action";action.value='+JSON.stringify(action)+';form.append(action);window.__qaPendingAction=true;setTimeout(()=>form.requestSubmit(),50);return true;})()');
    assert.equal(result,true,'Synthetic owner form not found');
    await eventually('owner action POST redirect '+action, async () => {
      return await evaluate('document.readyState==="complete" && !window.__qaPendingAction && location.pathname==="/platform/access" && !!document.querySelector("form[action^=\\"/platform/access/\\"]")');
    });
    await sleep(450);
  }
  await ownerAction('expire');
  assert.equal(entitlement()[0],'expired');
  await ownerAction('activate','CI-ANNUAL-ONE');
  const first = entitlement(); assert.equal(first[0],'active');assert.equal(first[1],'CI-ANNUAL-ONE');
  await ownerAction('renew','CI-ANNUAL-TWO');
  const renewed = entitlement(); assert.equal(renewed[1],'CI-ANNUAL-TWO');assert.ok(Number(renewed[2])>Number(first[2]));
  await ownerAction('renew','CI-ANNUAL-ONE');
  assert.deepEqual(entitlement(),renewed,'Previously applied payment reference extended entitlement');
  await ownerAction('suspend');
  assert.deepEqual(entitlement(),['suspended',renewed[1],renewed[2]]);
  await ownerAction('resume');
  assert.deepEqual(entitlement(),renewed);
  console.log('Production PostgreSQL: owner HTTP expire, activate, renew, historical reference rejection, suspend and resume all verified.');
  // Confirm actual owner form fits the mobile viewport, and switches locale
  // without losing the company form, then return to the normal viewport.
  for (const lang of ['fr','en']) {
    await command('Page.navigate',{url:base+'/locale/'+lang});
    await sleep(400);
    for (const width of [320,390,1280]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height:850,deviceScaleFactor:1,mobile:width<500});
      await openPage('/platform/access','form[action^="/platform/access/"] input[name="revision"]');
      const layout=await evaluate('(() => {const forms=[...document.querySelectorAll("form[action^=\\"/platform/access/\\"]")];const active=forms.filter(f=>f.getBoundingClientRect().width>0);return {lang:document.documentElement.lang,overflow:document.documentElement.scrollWidth>window.innerWidth+2,visible:active.length,controls:active.every(f=>[...f.querySelectorAll("input:not([type=hidden]),button")].every(e=>{const r=e.getBoundingClientRect();return r.left>=-1&&r.right<=window.innerWidth+2;}))};})()');
      assert.equal(layout.lang.split(/[-_]/)[0],lang,'Owner locale not applied');
      assert.ok(layout.visible>0 && layout.controls && !layout.overflow,'Owner form overflow or clipping '+lang+' '+width);
      console.log('Owner admin form '+lang+' '+width+'px fits without clipping.');
    }
  }
  await command('Emulation.clearDeviceMetricsOverride');


} finally {
  ws?.close();chrome?.kill();await sleep(300);
  if(folder) await rm(folder,{recursive:true,force:true});
  if(logoFolder) await rm(logoFolder,{recursive:true,force:true});
}
