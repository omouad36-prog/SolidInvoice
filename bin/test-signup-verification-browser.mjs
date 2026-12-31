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
const folder = await mkdtemp(join(tmpdir(), 'zfacture-verify-'));
const chrome = spawn(process.env.CHROME_BIN || 'google-chrome', [
  '--headless', '--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu',
  '--remote-debugging-port=0', '--user-data-dir=' + folder, 'about:blank',
], { stdio: 'ignore' });
let ws;
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function eventually(fn) {
  for (let i = 0; i < 100; i++) {
    try { const v = await fn(); if (v) return v; } catch {}
    await sleep(100);
  }
  throw Error('Browser timed out waiting for verification state');
}
try {
  const port = await eventually(async () => (await readFile(join(folder, 'DevToolsActivePort'), 'utf8')).split('\n')[0]);
  const target = await eventually(async () => (await (await fetch('http://127.0.0.1:' + port + '/json/list')).json()).find(x => x.type === 'page'));
  ws = new WebSocket(target.webSocketDebuggerUrl);
  await new Promise((resolve, reject) => { ws.addEventListener('open', resolve, {once:true}); ws.addEventListener('error', reject, {once:true}); });
  let id = 0;
  const pending = new Map();
  ws.addEventListener('message', e => {
    const data = JSON.parse(e.data);
    if (!pending.has(data.id)) return;
    const [resolve, reject] = pending.get(data.id);
    pending.delete(data.id);
    if (data.error) reject(Error(data.error.message)); else resolve(data.result);
  });
  const send = (method, params = {}) => new Promise((resolve, reject) => {
    const current = ++id; pending.set(current, [resolve, reject]); ws.send(JSON.stringify({id: current, method, params}));
  });
  const evaluate = async expression => {
    const r = await send('Runtime.evaluate', {expression, returnByValue: true});
    if (r.exceptionDetails) throw Error('Browser evaluation failed: ' + (r.exceptionDetails.exception?.description || r.exceptionDetails.text));
    return r.result.value;
  };
  const waitState = (expr) => eventually(() => evaluate(expr));
  await send('Page.enable');
  await send('Emulation.setDeviceMetricsOverride', {width:390, height:844, deviceScaleFactor:3, mobile:true});
  await send('Page.navigate', {url: base + '/signup/verify#' + synthetic});
  const expected = 'document.querySelector("#signup-token")?.type === "hidden" && document.querySelector("#signup-token").value === ' + JSON.stringify(synthetic);
  await waitState(expected + ' && location.hash === ""');
  console.log('Mobile fragment capture passed');
  const first = await evaluate('JSON.parse(sessionStorage.getItem(' + JSON.stringify(storeKey) + ')).expires');
  assert.ok(first > Date.now());
  let previous = await evaluate('document.body.dataset.generation');
  await send('Page.reload');
  await waitState('document.body.dataset.generation !== ' + JSON.stringify(previous) + ' && ' + expected);
  assert.equal(await evaluate('JSON.parse(sessionStorage.getItem(' + JSON.stringify(storeKey) + ')).expires'), first);
  console.log('Mobile reload passed');
  await evaluate('setTimeout(() => document.querySelector("#locale").click(), 50); true');
  await waitState('location.search === "?locale=en" && ' + expected);
  console.log('Mobile language switch passed');
  for (const error of ['password', 'mismatch', 'rate']) {
    await evaluate('document.querySelector("#test-case").value = ' + JSON.stringify(error) + '; HTMLFormElement.prototype.submit.call(document.querySelector("form")); true');
    await waitState('document.body.dataset.error === ' + JSON.stringify(error) + ' && ' + expected);
    assert.equal(await evaluate('JSON.parse(sessionStorage.getItem(' + JSON.stringify(storeKey) + ')).expires'), first);
  }
  await evaluate('document.querySelector("#test-case").value = "complete"; HTMLFormElement.prototype.submit.call(document.querySelector("form")); true');
  await waitState('document.body.dataset.error === "complete" && sessionStorage.getItem(' + JSON.stringify(storeKey) + ') === null');
  // Re-open a synthetic link then check an invalid/used response discards it.
  await send('Page.navigate', {url:base + '/signup/verify#' + synthetic});
  await waitState(expected + ' && location.hash === ""');
  await evaluate('document.querySelector("#test-case").value = "token"; HTMLFormElement.prototype.submit.call(document.querySelector("form")); true');
  await waitState('document.body.dataset.error === "token" && document.getElementById("signup-token").value === "" && sessionStorage.getItem(' + JSON.stringify(storeKey) + ') === null');
  console.log('Mobile Chromium verification script: fragment, reload, locale, retry, expiry retention and cleanup passed.');
} finally {
  ws?.close(); chrome.kill(); server.close();
  await sleep(250);
  await rm(folder, {recursive:true, force:true});
}
