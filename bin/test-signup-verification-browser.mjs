// Browser regression for the exact inline Twig verification script.
// The real backend/emailed token is separately exercised by PublicSignupTest.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const tpl = await readFile('src/UserBundle/Resources/views/Security/public_signup.html.twig', 'utf8');
const scripts = [...tpl.matchAll(/<script>([\s\S]*?)<\/script>/g)].map(x => x[1]);
const verify = scripts.find(x => x.includes("const key = 'zfacture.signup.verify'"));
const complete = scripts.find(x => x.includes("window.sessionStorage.removeItem('zfacture.signup.verify')"));
assert.ok(verify && complete, 'Expected current Twig verification scripts');
const synthetic = 'Synthetic_verification-token-123';
const storeKey = 'zfacture.signup.verify';
let generation = 0;
const server = createServer(async (req, res) => {
  if (req.url === '/locale/en') {
    res.writeHead(302, { Location: '/signup/verify?locale=en' }).end();
    return;
  }
  let posted = new URLSearchParams();
  if (req.method === 'POST') {
    let body = '';
    for await (const chunk of req) body += chunk;
    posted = new URLSearchParams(body);
  }
  const row = ++generation;
  const error = posted.get('case') || '';
  const token = error && error !== 'token' ? posted.get('token') || '' : '';
  const js = error === 'complete' ? complete : verify.replace("{{ discard_token|default(false) ? 'true' : 'false' }}", error === 'token' ? 'true' : 'false');
  res.writeHead(200, { 'Content-Type': 'text/html', 'Cache-Control': 'no-store' });
  res.end(`<!doctype html><html><body data-generation="${row}" data-error="${error}">
    <a id="locale" href="/locale/en">EN</a>
    <form method="post"><label id="signup-token-label">Code</label>
    <input id="signup-token" name="token" value="${token}"><input id="test-case" name="case">
    <button id="submit">Submit</button></form><script>${js}</script>
    </body></html>`);
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const base = 'http://127.0.0.1:' + server.address().port;
let folder, chrome, ws;
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function eventually(label, fn, timeoutMs = 30000) {
  const deadline = Date.now() + timeoutMs;
  let lastError = '';
  while (Date.now() < deadline) {
    try { const v = await fn(); if (v) return v; } catch (e) { lastError = e.message; }
    await sleep(150);
  }
  throw Error('Browser timed out during ' + label + (lastError ? ': ' + lastError : ''));
}
async function startBrowser() {
  // Retry only startup, not a failed assertion or test flow.
  for (let attempt = 1; attempt <= 2; attempt++) {
    try {
      folder = await mkdtemp(join(tmpdir(), 'zfacture-verify-'));
      chrome = spawn(process.env.CHROME_BIN || 'google-chrome', [
        '--headless', '--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu',
        '--disable-background-networking', '--disable-background-timer-throttling',
        '--disable-renderer-backgrounding', '--no-first-run', '--no-default-browser-check',
        '--remote-debugging-port=0', '--user-data-dir=' + folder, 'about:blank',
      ], { stdio: 'ignore' });
      const port = await eventually('Chrome DevTools startup', async () => (await readFile(join(folder, 'DevToolsActivePort'), 'utf8')).split('\n')[0]);
      const target = await eventually('Chrome page discovery', async () => (await (await fetch('http://127.0.0.1:' + port + '/json/list', {signal:AbortSignal.timeout(5000)})).json()).find(x => x.type === 'page'));
      ws = new WebSocket(target.webSocketDebuggerUrl);
      await new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(Error('DevTools WebSocket connection timeout')), 15000);
        ws.addEventListener('open', () => { clearTimeout(timer); resolve(); }, {once:true});
        ws.addEventListener('error', () => { clearTimeout(timer); reject(Error('DevTools WebSocket connection failed')); }, {once:true});
      });
      console.log('Mobile Chrome startup passed (attempt ' + attempt + ')');
      return;
    } catch (error) {
      try { ws?.close(); } catch {}
      chrome?.kill();
      await sleep(300);
      if (folder) await rm(folder, {recursive:true, force:true});
      if (attempt === 2) throw error;
      console.log('Mobile Chrome startup retry: ' + error.message);
      ws = chrome = folder = undefined;
    }
  }
}
try {
  await startBrowser();
  let id = 0;
  const pending = new Map();
  ws.addEventListener('message', e => {
    const data = JSON.parse(e.data);
    if (!pending.has(data.id)) return;
    const [resolve, reject, timer] = pending.get(data.id);
    clearTimeout(timer);
    pending.delete(data.id);
    if (data.error) reject(Error(data.error.message)); else resolve(data.result);
  });
  const send = (method, params = {}) => new Promise((resolve, reject) => {
    const current = ++id;
    const timer = setTimeout(() => { pending.delete(current); reject(Error('DevTools command timed out: ' + method)); }, 10000);
    pending.set(current, [resolve, reject, timer]); ws.send(JSON.stringify({id: current, method, params}));
  });
  const evaluate = async expression => {
    const r = await send('Runtime.evaluate', {expression, returnByValue: true});
    if (r.exceptionDetails) throw Error('Browser evaluation failed: ' + (r.exceptionDetails.exception?.description || r.exceptionDetails.text));
    return r.result.value;
  };
  const waitState = (label, expr) => eventually(label, () => evaluate('document.readyState === "complete" && !!document.body && (' + expr + ')'));
  await send('Page.enable');
  await send('Emulation.setDeviceMetricsOverride', {width:390, height:844, deviceScaleFactor:3, mobile:true});
  await send('Page.navigate', {url: base + '/signup/verify#' + synthetic});
  const expected = 'document.querySelector("#signup-token")?.type === "hidden" && document.querySelector("#signup-token").value === ' + JSON.stringify(synthetic);
  await waitState('initial verification fragment capture', expected + ' && location.hash === ""');
  console.log('Mobile fragment capture passed');
  const first = await evaluate('JSON.parse(sessionStorage.getItem(' + JSON.stringify(storeKey) + ')).expires');
  assert.ok(first > Date.now());
  let previous = await evaluate('document.body.dataset.generation');
  await send('Page.reload');
  await waitState('reload token persistence', 'document.body.dataset.generation !== ' + JSON.stringify(previous) + ' && ' + expected);
  assert.equal(await evaluate('JSON.parse(sessionStorage.getItem(' + JSON.stringify(storeKey) + ')).expires'), first);
  console.log('Mobile reload passed');
  await evaluate('setTimeout(() => document.querySelector("#locale").click(), 50); true');
  await waitState('locale switch token persistence', 'location.search === "?locale=en" && ' + expected);
  console.log('Mobile language switch passed');
  for (const error of ['password', 'mismatch', 'rate']) {
    await evaluate('document.querySelector("#test-case").value = ' + JSON.stringify(error) + '; setTimeout(() => HTMLFormElement.prototype.submit.call(document.querySelector("form")), 50); true');
    await waitState(error + ' retry', 'document.body.dataset.error === ' + JSON.stringify(error) + ' && ' + expected);
    assert.equal(await evaluate('JSON.parse(sessionStorage.getItem(' + JSON.stringify(storeKey) + ')).expires'), first);
  }
  await evaluate('document.querySelector("#test-case").value = "complete"; setTimeout(() => HTMLFormElement.prototype.submit.call(document.querySelector("form")), 50); true');
  await waitState('success token cleanup', 'document.body.dataset.error === "complete" && sessionStorage.getItem(' + JSON.stringify(storeKey) + ') === null');
  // Re-open a synthetic link then check an invalid/used response discards it.
  await send('Page.navigate', {url:base + '/signup/verify#' + synthetic});
  await waitState('reopened verification fragment capture', expected + ' && location.hash === ""');
  await evaluate('document.querySelector("#test-case").value = "token"; setTimeout(() => HTMLFormElement.prototype.submit.call(document.querySelector("form")), 50); true');
  await waitState('invalid link token cleanup', 'document.body.dataset.error === "token" && document.getElementById("signup-token").value === "" && sessionStorage.getItem(' + JSON.stringify(storeKey) + ') === null');
  console.log('Mobile Chromium verification script: fragment, reload, locale, retry, expiry retention and cleanup passed.');
} finally {
  ws?.close(); chrome?.kill(); server.close();
  await sleep(300);
  if (folder) await rm(folder, {recursive:true, force:true});
}
