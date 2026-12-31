// Inspect actual FR/EN storefront HTML rendered by the synthetic HTTP test.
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
  for (const width of [1280,390,320]) {
    await command('Emulation.setDeviceMetricsOverride',{width,height:844,deviceScaleFactor:1,mobile:width<700});
    for (const locale of ['fr','en']) {
      const url=pathToFileURL(resolve('build/logs/storefront-'+locale+'.html')).href;
      await command('Page.navigate',{url});
      await eventually(locale+' '+width+' actual page',()=>evaluate('document.readyState === "complete" && document.documentElement.lang === '+JSON.stringify(locale)+' && !!document.querySelector("[data-published-product]")'));
      await evaluate('document.querySelectorAll("details").forEach(x => x.open = true); true');
      const report=await evaluate(`(() => {
        const width=window.innerWidth;
        const visible=[...document.querySelectorAll('input:not([type="hidden"]), textarea, button, summary, .card, .service, .button')].filter(x=>x.getClientRects().length>0);
        return { viewport:width, scroll:document.documentElement.scrollWidth, count:visible.length,
          overflow:visible.filter(x=> {const b=x.getBoundingClientRect();return b.left < -1 || b.right > width+1;}).map(x=>x.tagName) };
      })()`);
      assert.equal(report.viewport,width);
      assert.ok(report.count>=10,'Expected open product and service forms');
      assert.ok(report.scroll<=width+1,locale+' '+width+' viewport overflow: '+JSON.stringify(report));
      assert.deepEqual(report.overflow,[],locale+' '+width+' content overflow');
      console.log('Actual storefront '+locale.toUpperCase()+' at '+width+'px: products, open forms and CTA fit without horizontal clipping.');
    }
  }
  for (const width of [1280,390,320]) {
    await command('Emulation.setDeviceMetricsOverride',{width,height:844,deviceScaleFactor:1,mobile:width<700});
    for (const locale of ['fr','en']) {
      const url=pathToFileURL(resolve('build/logs/storefront-catalogue-'+locale+'.html')).href;
      await command('Page.navigate',{url});
      await eventually('Large '+locale+' '+width+' catalogue',()=>evaluate('document.readyState === "complete" && document.documentElement.lang === '+JSON.stringify(locale)+' && document.querySelectorAll("[data-published-product]").length === 24'));
      const initial=await evaluate(`(() => {
        const grid=document.querySelector('[data-catalogue-grid]');
        return {viewport:innerWidth,scroll:document.documentElement.scrollWidth,columns:getComputedStyle(grid).gridTemplateColumns.split(' ').length,
          filter:!!document.querySelector('form[role="search"] input[type="search"]'),categories:!!document.querySelector('select[name="category"]'),next:!!document.querySelector('a[rel="next"]')};
      })()`);
      assert.equal(initial.viewport,width);
      assert.equal(initial.columns,width===1280?4:2);
      assert.ok(initial.scroll<=width+1,JSON.stringify(initial));
      assert.ok(initial.filter && initial.categories && initial.next);
      await evaluate('window.scrollTo(0,document.querySelector("#products").offsetTop); true');
      if (locale==='fr' && width!==320) {
        const shot=await command('Page.captureScreenshot',{format:'png'});
        await writeFile('build/logs/storefront-catalogue-'+width+'.png',Buffer.from(shot.data,'base64'));
      }
      await evaluate('document.querySelector("[data-published-product] details").open=true; true');
      const opened=await evaluate(`(() => {
        const grid=document.querySelector('[data-catalogue-grid]').getBoundingClientRect();
        const card=document.querySelector('[data-published-product]').getBoundingClientRect();
        const visible=[...document.querySelectorAll('input:not([type="hidden"]),textarea,button,summary,select')].filter(x=>x.getClientRects().length>0);
        return {width:card.width,gridWidth:grid.width,scroll:document.documentElement.scrollWidth,overflow:visible.filter(x=>{const r=x.getBoundingClientRect();return r.left < -1 || r.right > innerWidth+1;}).map(x=>x.tagName)};
      })()`);
      assert.ok(Math.abs(opened.width-opened.gridWidth)<2,'Native detail must span full catalogue: '+JSON.stringify(opened));
      assert.ok(opened.scroll<=width+1,JSON.stringify(opened));
      assert.deepEqual(opened.overflow,[]);
      console.log('Actual '+locale.toUpperCase()+' large catalogue '+width+'px: '+initial.columns+' columns, search/category/pagination, full-width request form without clipping.');
    }
  }
} finally {
  ws?.close();chrome?.kill();await sleep(300);
  if(folder) await rm(folder,{recursive:true,force:true});
}
