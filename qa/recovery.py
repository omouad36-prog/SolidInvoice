import os, sys, time, re, requests, subprocess, html, pathlib
from playwright.sync_api import sync_playwright, expect
ROOT='http://127.0.0.1:8765'
LANG=os.environ['QA_LANGUAGE']
EMAIL='qa-mobile@example.invalid'
OLD=os.environ['QA_PASSWORD']
NEW='synthetic recovery phrase 2027'
OUT=pathlib.Path('qa-results');OUT.mkdir(exist_ok=True)
secrets=[]
def passed(line): print('PASS '+line,flush=True)
def db(sql):
    return subprocess.check_output(['docker','exec','mobile-db','psql','-U','solidinvoice','-d','solidinvoice','-Atc',sql],text=True).strip()
def login(page,pw):
    page.goto(ROOT+'/login?lang='+LANG)
    page.locator('input[name="_username"]').fill(EMAIL)
    page.locator('input[name="_password"]').fill(pw)
    page.locator('button[type=submit]').click()
    page.wait_for_url(lambda u: '/login' not in u)
def request_reset(page):
    page.goto(ROOT+'/forgot-password?lang='+LANG)
    page.locator('input[name="reset_password_request_form[email]"]').fill(EMAIL)
    page.locator('form:has(input[name="reset_password_request_form[email]"]) button[type=submit]').click()
    page.wait_for_url('**/forgot-password/check')
def mail():
    rows=requests.get('http://127.0.0.1:8025/api/v1/messages',timeout=10).json().get('messages') or []
    return [requests.get('http://127.0.0.1:8025/api/v1/message/'+m['ID'],timeout=10).json() for m in rows if EMAIL in str(m.get('To',[]))]
def get_link(count):
    for _ in range(40):
        ms=mail()
        if len(ms)>=count:
            assert len(ms)==count
            break
        time.sleep(.5)
    else: raise RuntimeError('Missing captured local recovery message')
    expected='Votre demande de réinitialisation du mot de passe' if LANG=='fr' else 'Your password reset request'
    m=ms[0];assert m.get('Subject')==expected
    body=html.unescape((m.get('HTML') or '')+' '+(m.get('Text') or ''))
    assert '/forgot-password/reset/' not in body
    match=re.search(r'https://quote\.example\.test/forgot-password/recover\?lang='+LANG+r'#([A-Za-z0-9_-]+)',body)
    assert match,'Missing expected fragment link'
    token=match.group(1);secrets.append(token)
    return token
def open_link(page,token):
    network=[]
    page.on('request',lambda r:network.append((r.method,r.url.split('#')[0],r.headers.get('referer','').split('#')[0])))
    resp=page.goto(ROOT+'/forgot-password/recover?lang='+LANG+'#'+token)
    expect(page.locator('#recovery-token')).to_have_value(token)
    assert page.evaluate('location.hash')==''
    assert page.locator('#recovery-token').get_attribute('type')=='password'
    assert resp.headers['referrer-policy']=='no-referrer'
    assert 'no-store' in resp.headers['cache-control']
    assert "default-src 'none'" in resp.headers['content-security-policy'] and 'nonce-' in resp.headers['content-security-policy']
    assert page.locator('html').get_attribute('lang')==LANG
    assert not any(method=='POST' or token in url or token in referer for method,url,referer in network)
    dim=page.evaluate('({w:innerWidth,sw:document.documentElement.scrollWidth})')
    assert dim['sw']<=dim['w']+3
    return page.locator('input[name="_token"]').input_value()
def reset_form(page,pw):
    page.locator('input[name="change_password_form[plainPassword][first]"]').fill(pw)
    page.locator('input[name="change_password_form[plainPassword][second]"]').fill(pw)
    page.locator('form:has(input[name="change_password_form[plainPassword][first]"]) button[type=submit]').click()
    page.wait_for_url('**/login')
with sync_playwright() as p:
    browser=p.chromium.launch(headless=True,**({'executable_path':os.getenv('QA_CHROME')} if os.getenv('QA_CHROME') else {}))
    def ctx(): return browser.new_context(viewport={'width':390,'height':844},is_mobile=True,has_touch=True,locale='fr-CA' if LANG=='fr' else 'en-CA')
    try:
        setup=ctx();owner=setup.new_page();login(owner,OLD)
        owner.goto(ROOT+'/locale/'+LANG);setup.close()
        c=ctx();page=c.new_page();request_reset(page)
        token=get_link(1)
        request_reset(page);time.sleep(1);assert len(mail())==1
        passed('Localized actual email contains only fragment link; duplicate request throttled')
        # GET by a scanner has no token state and does not consume the reset request.
        scanner=ctx();scan=scanner.new_page();r=scan.goto(ROOT+'/forgot-password/recover?lang='+LANG);assert r.status==200
        assert scan.goto(ROOT+'/forgot-password/reset').status==404
        scanner.close()
        csrf=open_link(page,token)
        assert db('SELECT count(*) FROM reset_password_request')=='1'
        bad=page.request.post(ROOT+'/forgot-password/recover?lang='+LANG,form={'_token':'wrong','token':token})
        assert bad.status==403 and 'no-store' in bad.headers['cache-control']
        passed('Mobile explicit fragment capture, no GET mutation, no token in network path/referrer, CSP and CSRF enforced')
        page.screenshot(path=str(OUT/'recovery-mobile.png'),full_page=True)
        page.locator('form:has(#recovery-token) button').click()
        page.wait_for_url('**/forgot-password/reset')
        assert page.locator('html').get_attribute('lang').startswith(LANG)
        reset_form(page,NEW)
        assert db('SELECT count(*) FROM reset_password_request')=='0'
        login(page,NEW)
        passed('Explicit POST and actual password form; one-use token consumed and new password login works')
        c.close()
        replay=ctx();rp=replay.new_page();open_link(rp,token)
        rp.locator('form:has(#recovery-token) button').click()
        expect(rp.locator('[data-recovery-unavailable]')).to_be_visible()
        assert db('SELECT count(*) FROM reset_password_request')=='0'
        passed('Consumed link replay rejected')
        request_reset(rp);expired=get_link(2)
        column=db("SELECT column_name FROM information_schema.columns WHERE table_name='reset_password_request' AND lower(replace(column_name,'_',''))='expiresat'")
        assert re.fullmatch(r'[A-Za-z_]+',column)
        db('UPDATE reset_password_request SET "'+column+'"=NOW()-interval \'1 minute\'')
        # Manual paste fallback without a fragment (no JavaScript required).
        rp.goto(ROOT+'/forgot-password/recover?lang='+LANG)
        rp.locator('#recovery-token').fill(expired)
        rp.locator('form:has(#recovery-token) button').click()
        expect(rp.locator('[data-recovery-unavailable]')).to_be_visible()
        request_reset(rp);fresh=get_link(3)
        assert fresh!=expired
        passed('Expired link rejected, new recovery email issued after expiry')
        csrf=open_link(rp,fresh)
        # Test direct form POST rate limit without changing password or logging credentials.
        for n in range(12):
            r=rp.request.post(ROOT+'/forgot-password/recover?lang='+LANG,form={'_token':csrf,'token':fresh},max_redirects=0)
            assert r.status in (302,303), 'Valid handoff unexpectedly denied'
        r=rp.request.post(ROOT+'/forgot-password/recover?lang='+LANG,form={'_token':csrf,'token':fresh},max_redirects=0)
        assert r.status==200 and 'data-recovery-unavailable' in r.text()
        passed('Token-specific recovery handoff rate limit enforced')
        replay.close()
        logs=subprocess.run(['docker','logs','mobile-app'],capture_output=True,text=True,check=True).stdout
        # Docker logs may route application output to stderr as well.
        stderr=subprocess.run(['docker','logs','mobile-app'],capture_output=True,text=True,check=True).stderr
        assert all(secret not in logs and secret not in stderr for secret in secrets), 'A synthetic raw recovery token appeared in application access logs'
        passed('No raw recovery token in actual production container logs')
    except Exception as e:
        msg=str(e)
        for secret in secrets+[OLD,NEW]:
            if secret: msg=msg.replace(secret,'[REDACTED]')
        print('FAIL '+type(e).__name__+' '+msg[:1200],flush=True)
        sys.exit(1)
    finally: browser.close()
