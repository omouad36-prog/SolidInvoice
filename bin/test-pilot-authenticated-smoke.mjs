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
  await mkdir('build/logs/dashboard-premium',{recursive:true});
  async function captureDashboard(state) {
    for(const locale of ['fr','en']){
      await command('Emulation.clearDeviceMetricsOverride');
      await openPage('/dashboard','.dashboard-page--premium');
      const localeSelector='.si-locale-switcher a[hreflang="'+locale+'-CA"]';
      const link=await evaluate('document.querySelector('+JSON.stringify(localeSelector)+').href');
      assert.ok(link.startsWith(base));
      await evaluate('document.querySelector('+JSON.stringify(localeSelector)+').click(); true');
      await sleep(700);
      await eventually('dashboard switched '+locale,()=>evaluate('location.pathname === "/dashboard" && document.readyState === "complete" && document.documentElement.lang.toLowerCase().startsWith('+JSON.stringify(locale)+') && !!document.querySelector(".dashboard-page--premium")'));
      await openPage('/dashboard','.dashboard-page--premium');
      assert.equal(await evaluate('document.querySelectorAll(".dashboard-command-bar .quick-actions-grid a").length'),4,'Four real quick actions');
      assert.equal(await evaluate('document.querySelectorAll(".dashboard-overview .stat-card").length'),4,'Four real primary stats');
      assert.equal(await evaluate('!!document.querySelector("a[href*=\\\"/invoices/recurring\\\"]")'),true,'Recurring invoices must remain');
      if(state==='populated'){
        await eventually('Populated chart and attention data',()=>evaluate('!!document.querySelector(".attention-item--danger") && !!document.querySelector(".activity-timeline") && !!document.querySelector(".dashboard-revenue-chart") && !!document.querySelector(".dashboard-donut-chart")'));
        const totals=await evaluate(`(() => {
          const root=document.querySelector('.dashboard-hero-stats');
          const parse=x=>Number(x.textContent.replace(/[^0-9]/g,''));
          return {outstanding:parse(root.querySelector('.stat-card:first-child .money-amount')),overdue:parse(root.querySelector('.stat-card--urgent .stat-subvalue .money-amount'))};
        })()`);
        assert.equal(totals.outstanding,1722327,'Fixture must render actual outstanding invoice balances');
        assert.equal(totals.overdue,405862,'Fixture must render actual overdue balances');
        const dates=await evaluate('[...document.querySelectorAll(".attention-item-date")].map(x=>x.textContent.trim())');
        assert.ok(dates.length>=3,'Expected three actual attention dates');
        assert.ok(dates.every(x=>locale==='fr'?/^\d{1,2}\s+\p{L}/u.test(x):/^[A-Z][a-z]{2}\s+\d{1,2}$/.test(x)),JSON.stringify({locale,dates}));
        console.log('Localized '+locale+' attention dates: '+dates.join(', '));
      } else {
        assert.equal(await evaluate('!!document.querySelector(".attention-empty")'),true,'Synthetic empty state');
      }
      for(const width of [1440,1280,390,320]){
        const height=width>=1280?1000:844;
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<700});
        await evaluate('window.scrollTo(0,0); true');
        await sleep(400);
        const check=await evaluate(`(() => {
          const root=document.querySelector('.dashboard-page--premium');
          const visible=[...root.querySelectorAll('.card,.stat-card,.stat-value,.money,.quick-action-btn,.attention-item,.activity-content,input:not([type="hidden"]),button')].filter(x=>x.getClientRects().length>0 && !x.closest('.offcanvas:not(.show)'));
          const overflow=visible.filter(x=>{const r=x.getBoundingClientRect();return r.left < -1 || r.right > innerWidth+1;}).map(x=>x.className);
          const internal=[...root.querySelectorAll('.stat-card,.attention-item,.quick-action-btn')].filter(x=>x.scrollWidth>x.clientWidth+3).map(x=>x.className);
          return {lang:document.documentElement.lang,width:innerWidth,scroll:document.documentElement.scrollWidth,overflow,internal,authenticated:!!root,hasLogin:!!document.querySelector("form input[autocomplete=current-password]")};
        })()`);
        const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
        await writeFile('build/logs/dashboard-premium/dashboard-'+state+'-'+locale+'-'+width+'.png',Buffer.from(shot.data,'base64'));
        assert.ok(check.authenticated && !check.hasLogin);
        assert.equal(check.width,width);
        assert.ok(check.scroll<=width+1,JSON.stringify(check));
        assert.deepEqual(check.overflow,[],JSON.stringify(check));
        assert.deepEqual(check.internal,[],JSON.stringify(check));
        if(width===1440){
          const layout=await command('Page.getLayoutMetrics');
          const totalHeight=Math.min(5000,Math.ceil(layout.cssContentSize.height));
          const full=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,clip:{x:0,y:0,width:1440,height:totalHeight,scale:1}});
          await writeFile('build/logs/dashboard-premium/dashboard-'+state+'-'+locale+'-full.png',Buffer.from(full.data,'base64'));
        }
        if(width===390){
          const toggle='document.querySelector(".navbar-vertical .navbar-toggler")';
          assert.equal(await evaluate('!!'+toggle),true,'Mobile nav toggle must remain');
          await evaluate(toggle+'.click();true');
          await eventually('Mobile sidebar opens',()=>evaluate('!!document.querySelector(".navbar-vertical .navbar-collapse.show") && !document.querySelector(".navbar-vertical .navbar-collapse.collapsing")'));
          assert.equal(await evaluate('Array.from(document.querySelectorAll(\'a[href="/storefront"]\')).some(x=>x.getClientRects().length>0)'),true);
          // Bootstrap updates aria-expanded before its CSS transition finishes.
          // Wait for the expanded state, then click the actual close control.
          await sleep(300);
          await evaluate(toggle+'.click();true');
          await eventually('Mobile sidebar closes',()=>evaluate(toggle+'.getAttribute("aria-expanded")!=="true" && !document.querySelector(".navbar-vertical .navbar-collapse.show,.navbar-vertical .navbar-collapse.collapsing")'));
          const create='Array.from(document.querySelectorAll(".si-create-menu button")).find(x=>x.getClientRects().length>0)';
          await evaluate(create+'.click();true');
          await eventually('Actual Create dropdown opens',()=>evaluate(create+'.getAttribute("aria-expanded")==="true"'));
          await sleep(200);
          await evaluate(create+'.click();true');
          await eventually('Actual Create dropdown closes',()=>evaluate(create+'.getAttribute("aria-expanded")==="false"'));
          if(state==='empty' && locale==='fr' && await evaluate('!!document.querySelector("[data-bs-target=\\\"#onboardingOffcanvas\\\"]")')){
            await evaluate('document.querySelector("[data-bs-target=\\\"#onboardingOffcanvas\\\"]").click();true');
            await eventually('Checklist offcanvas opens',()=>evaluate('!!document.querySelector("#onboardingOffcanvas.show")'));
            await evaluate('document.querySelector("#onboardingOffcanvas [data-bs-dismiss=offcanvas]").click();true');
            await eventually('Checklist offcanvas closes',()=>evaluate('!document.querySelector("#onboardingOffcanvas.show")'));
          }
        }
        console.log('Premium actual '+state+' dashboard '+locale+' '+width+'px verified without overflow.');
      }
    }
  }
  await captureDashboard('empty');
  const seeded=spawnSync('docker',['exec','-e','GITHUB_ACTIONS=true','-w','/app','pilot-app','php','bin/console','zfacture:qa-dashboard-fixtures','--env=prod','--no-interaction'],{encoding:'utf8'});
  assert.equal(seeded.status,0,'Disposable fixture command: '+seeded.stdout+' '+seeded.stderr);
  await captureDashboard('populated');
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
