// Inspect actual FR/EN account emails captured from synthetic HTTP flows.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const sleep = ms => new Promise(r => setTimeout(r, ms));
let folder, chrome, ws;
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
      folder = await mkdtemp(join(tmpdir(), 'storefront-mobile-'));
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
  await command('Network.setBlockedURLs',{urls:['http://*','https://*']});
  for (const width of [320,390,1280]) {
    await command('Emulation.setDeviceMetricsOverride',{width,height:844,deviceScaleFactor:1,mobile:width<700});
    for (const flow of ['reset','signup']) for (const locale of ['fr','en']) {
      const file='auth-'+flow+'-'+locale;
      await command('Page.navigate',{url:pathToFileURL(resolve('build/logs/'+file+'.html')).href});
      await eventually(file+' rendered',()=>evaluate('document.readyState === "complete" && !!document.querySelector(".zf-account-mail")'));
      const report=await evaluate(`(() => {
        const shell=document.querySelector('.zf-account-mail');
        const actions=[...shell.querySelectorAll('a[href*="/forgot-password/recover"], a[href*="/signup/verify"]')];
        return {locale:document.documentElement.lang,viewport:innerWidth,scroll:document.documentElement.scrollWidth,actions:actions.length,same:actions.every(a=>a.href===actions[0].href),fragment:actions.every(a=>a.hash.length>1),literal:/<strong>[^<]/.test(document.body.innerText),overflow:[...shell.querySelectorAll('h1,p,a,table')].filter(e=>{const r=e.getBoundingClientRect(); return r.left< -1||r.right>innerWidth+1}).length };
      })()`);
      assert.equal(report.locale,locale+'-CA');
      assert.equal(report.viewport,width);
      assert.ok(report.scroll<=width+1&&report.overflow===0,JSON.stringify(report));
      assert.equal(report.actions,2);
      assert.ok(report.same&&report.fragment&&!report.literal);
      const shot=await command('Page.captureScreenshot',{format:'png'});
      await writeFile('build/logs/'+file+'-'+width+'.png',Buffer.from(shot.data,'base64'));
      console.log(file+' at '+width+'px: no clipping; both links preserve fragment, no literal HTML.');
    }
  }
} finally {
  try {ws?.close();} catch {}
  chrome?.kill();
  if(folder) await rm(folder,{recursive:true,force:true});
}
