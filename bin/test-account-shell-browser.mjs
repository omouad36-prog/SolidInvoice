// Render genuine account pages from isolated functional HTTP tests with compiled CSS.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve, extname } from 'node:path';
import { createServer } from 'node:http';


const publicDir = resolve('public');
const fixtureDir = resolve('build/logs');
const types={'.html':'text/html; charset=utf-8','.css':'text/css; charset=utf-8','.js':'application/javascript','.png':'image/png','.svg':'image/svg+xml','.woff2':'font/woff2','.woff':'font/woff','.webp':'image/webp','.ttf':'font/ttf'};
const server=createServer(async(req,res)=>{
  const path=new URL(req.url,'http://localhost').pathname;
  try {
    const fixture=/^\/account-ui-(login|signup|verify|recovery)-(fr|en)\.html$/.test(path);
    const root=fixture?fixtureDir:publicDir;
    const file=resolve(root,'.'+path);
    if(!file.startsWith(root+'/')) {res.writeHead(403).end();return;}
    const body=await readFile(file);
    res.writeHead(200,{'Content-Type':types[extname(file)]||'application/octet-stream','Cache-Control':'no-store'});
    res.end(body);
  } catch {res.writeHead(404).end();}
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const base='http://127.0.0.1:'+server.address().port;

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
  for(const width of [320,390,1024,1440]) {
    await command('Emulation.setDeviceMetricsOverride',{width,height:width<900?900:1000,deviceScaleFactor:1,mobile:width<700});
    await command('Emulation.setEmulatedMedia',{features:[{name:'prefers-reduced-motion',value:'reduce'}]});
    for(const flow of ['login','signup','verify','recovery']) for(const locale of ['fr','en']) {
      const file='account-ui-'+flow+'-'+locale;
      await command('Page.navigate',{url:base+'/'+file+'.html'});
      await eventually(file+' loaded',()=>evaluate('document.readyState === "complete" && !!document.querySelector("[data-zfacture-account-shell]")'));
      const report=await evaluate(`(() => {
        const shell=document.querySelector('[data-zfacture-account-shell]');
        const f=shell.querySelector('.zf-account-form');
        const story=shell.querySelector('.zf-account-story');
        const main=shell.querySelector('.zf-account-main');
        const relevant=[...f.querySelectorAll('h1,h2,form input:not([type=hidden]),button,a')].filter(e=>e.getClientRects().length);
        const clipping=relevant.filter(e=>{const r=e.getBoundingClientRect();return r.left < -1 || r.right > innerWidth+1;}).length;
        return {viewport:innerWidth,scroll:document.documentElement.scrollWidth,clipping,storyVisible:getComputedStyle(story).display!=='none',formExists:!!f.querySelector('form'),language:shell.querySelector('.zf-account-languages [aria-current=true]')?.getAttribute('hreflang'),formWidth:f.getBoundingClientRect().width,mainWidth:main.getBoundingClientRect().width,shellWidth:shell.getBoundingClientRect().width,outerBrand:[...document.querySelectorAll('.navbar-brand')].filter(x=>x.getClientRects().length).length,storyClips:story.scrollWidth>story.clientWidth+1,styles: getComputedStyle(shell).display};
      })()`);
      assert.equal(report.viewport,width);
      assert.ok(report.scroll<=width+1&&report.clipping===0,JSON.stringify(report));
      assert.equal(report.storyVisible,width>=900);
      assert.equal(report.styles,width>=900?'grid':'flex');
      assert.equal(report.language,locale+'-CA');
      assert.ok(report.formExists&&report.formWidth>=Math.min(280,width-36)&&report.formWidth<=report.mainWidth,JSON.stringify(report));
      assert.ok(report.shellWidth>=width-2&&!report.storyClips&&report.outerBrand===0,JSON.stringify(report));
      if (flow === 'login') {
        await eventually('accessible password toggle connected', () => evaluate('!!document.querySelector("[data-zfacture-password-ready=true]")'));
        const pwState = () => evaluate(`(() => { const i = document.querySelector('#zf-login-password'), b = document.querySelector('button[aria-controls="zf-login-password"]'); return [i.type, b.getAttribute('aria-pressed'), b.type, b.getAttribute('aria-label')]; })()`);
        const initial = await pwState();
        assert.equal(initial[0], 'password');
        assert.equal(initial[1], 'false');
        assert.equal(initial[2], 'button');
        assert.equal(initial[3], locale === 'fr' ? 'Afficher le mot de passe' : 'Show password');
        await evaluate(`document.querySelector('button[aria-controls="zf-login-password"]').click()`);
        await eventually('password revealed with pressed state', async () => (await pwState()).slice(0,2).join('/') === 'text/true');
        await evaluate(`document.querySelector('button[aria-controls="zf-login-password"]').focus()`);
        await command('Input.dispatchKeyEvent', {type:'keyDown',key:' ',code:'Space',windowsVirtualKeyCode:32});
        await command('Input.dispatchKeyEvent', {type:'keyUp',key:' ',code:'Space',windowsVirtualKeyCode:32});
        await eventually('password concealed with unpressed state', async () => (await pwState()).slice(0,2).join('/') === 'password/false');
        console.log('Password toggle: native button and accessible state verified for '+locale+' at '+width+'px.');
      }
      const shot=await command('Page.captureScreenshot',{format:'png'});
      await writeFile('build/logs/'+file+'-'+width+'.png',Buffer.from(shot.data,'base64'));
      console.log(file+' at '+width+'px: responsive form, correct locale and preview visibility, no clipping.');
    }
  }
} finally {
  try {ws?.close();} catch {}
  chrome?.kill();
  server.close();
  if(folder) await rm(folder,{recursive:true,force:true});
}
