"""Browser QA of the exact ZFacture release, entirely within an ephemeral CI environment."""
import json, os, re, subprocess, pathlib, sys, time, html, requests, email, email.policy, base64
from PIL import Image, ImageDraw
from playwright.sync_api import sync_playwright, expect
ROOT = "http://127.0.0.1:8765"
LANG=os.getenv('QA_LANGUAGE','fr')
OUT = pathlib.Path("qa-results") / LANG
OUT.mkdir(parents=True,exist_ok=True)
results = []
client_id = None
invoice_url = None
quote_url = None

def record(label, passed, detail=""):
    results.append(dict(check=label, passed=passed, detail=str(detail)))
    print(("PASS " if passed else "FAIL ") + label + (" — " + str(detail) if detail else ""), flush=True)

def goto(page, path, status=200):
    response = page.goto(ROOT + path, wait_until="domcontentloaded")
    assert response and response.status == status, f"{path}: HTTP {response.status if response else None}"
    if status == 200:
        assert "/login" not in page.url or path == "/login", f"Unexpected redirect to login from {path}"
    return response

def test(page, label, fn):
    try:
        detail = fn()
        record(label, True, detail or "")
    except Exception as e:
        record(label, False, str(e)[:1400])
        try:
            page.screenshot(path=str(OUT / (re.sub(r"[^a-zA-Z0-9]+","-",label) + ".png")), full_page=True, timeout=8000)
            print("STATE", page.url, page.locator("body").inner_text(timeout=4000)[:1200].replace("\n"," | "), flush=True)
        except Exception:
            pass

def visible(page, sel):
    return page.locator(sel).first

def check_layout(page, label):
    page.wait_for_timeout(250)
    dim=page.evaluate("""() => ({viewport: innerWidth, doc: document.documentElement.scrollWidth, body: document.body.scrollWidth, h1: document.querySelector('h1,h2')?.innerText?.slice(0,100)})""")
    if dim["doc"] > dim["viewport"] + 3:
        detail=page.evaluate("""() => ({offenders:[...document.querySelectorAll('body *')].filter(e=>e.getBoundingClientRect().right>innerWidth+4).map(e=>({tag:e.tagName,cls:String(e.className).slice(0,120),right:Math.round(e.getBoundingClientRect().right),left:Math.round(e.getBoundingClientRect().left),overflow:getComputedStyle(e).overflowX,pos:getComputedStyle(e).position})).slice(0,30),chain:(()=>{let e=document.querySelector('.datagrid-table');const a=[];while(e){let r=e.getBoundingClientRect(),s=getComputedStyle(e);a.push({tag:e.tagName,cls:String(e.className).slice(0,100),width:r.width,left:r.left,right:r.right,scroll:e.scrollWidth,overflow:s.overflowX,display:s.display,contain:s.contain,position:s.position});e=e.parentElement}return a})()})""")
        print("LAYOUT DETAILS",label,json.dumps(detail),flush=True)
    assert dim["doc"] <= dim["viewport"] + 3, json.dumps(dim, ensure_ascii=False)
    return json.dumps(dim, ensure_ascii=False)

def login(page):
    goto(page, "/login")
    page.locator('input[name="_username"]').fill("qa-mobile@example.invalid")
    page.locator('input[name="_password"]').fill(os.environ["QA_PASSWORD"])
    page.locator('button[type="submit"]').click()
    page.wait_for_url(lambda u: "/login" not in u)
    return page.url

def company_setup(page):
    goto(page, "/create-company")
    page.locator('input[name$="[name]"]').fill("QA PAM Creation Print Rehearsal")
    submit=page.get_by_role("button",name=re.compile("Créer l.entreprise|Create Company",re.I))
    submit.click()
    page.wait_for_url(lambda u: "/create-company" not in u)
    # Provision access ONLY for the synthetic workspace in the disposable CI database.
    psql=subprocess.run(["docker","exec","mobile-db","psql","-U","solidinvoice","-d","solidinvoice","-v","ON_ERROR_STOP=1","-Atc",
        "UPDATE companies SET access_status='active', access_activated_at=now(), access_expires_at=now()+interval '12 months', access_is_pilot=true WHERE name='QA PAM Creation Print Rehearsal' RETURNING name"], check=True, text=True, capture_output=True)
    assert "QA PAM Creation Print Rehearsal" in psql.stdout
    goto(page,"/dashboard")
    return "Synthetic active CAD tenant"

def menu_check(page):
    goto(page,"/dashboard")
    # The UI uses either a sidebar toggle or navbar-toggler; inspect only visible controls.
    visible_links=page.locator('a[href="/products"]:visible')
    if visible_links.count()==0:
        candidates=page.locator('button.navbar-toggler:visible, button[data-bs-toggle="offcanvas"]:visible, button[aria-label*="navigation" i]:visible, button[aria-label*="menu" i]:visible, button[data-action*="sidebar"]:visible')
        for i in range(candidates.count()):
            try:
                candidate=candidates.nth(i)
                candidate.click(timeout=1800)
                page.wait_for_timeout(250)
                if page.locator('a[href="/products"]:visible').count(): break
            except Exception: pass
        expect(page.locator('a[href="/products"]:visible').first).to_be_visible(timeout=3000)
    for href in ["/products","/expenses","/reports"]:
        expect(page.locator(f'a[href="{href}"]:visible').first).to_be_visible(timeout=3000)
    return "Product, expense and report navigation accessible"


MERCHANT="QA PAM Creation Print Rehearsal"
SLUG="qa-pam-print-rehearsal"
PRODUCT="QA Chandail personnalise"
BUYER="qa-buyer@example.invalid"
INTERAC="qa-interac@example.invalid"
INSTRUCTION="QA - virement synthetique seulement" if LANG=='fr' else 'QA - synthetic transfer only'

def postgres(q):
    return subprocess.run(["docker","exec","mobile-db","psql","-U","solidinvoice","-d","solidinvoice","-v","ON_ERROR_STOP=1","-Atc",q],check=True,text=True,capture_output=True).stdout.strip()

def capture_messages():
    metas=requests.get("http://127.0.0.1:8025/api/v1/messages",timeout=8).json().get("messages") or []
    messages=[]
    for meta in metas:
        msg=requests.get("http://127.0.0.1:8025/api/v1/message/"+meta["ID"],timeout=8).json()
        # Discard addresses other than the synthetic quote buyer so owner status notification does not skew counts.
        if BUYER not in json.dumps(msg.get("To",meta.get("To",[]))):
            continue
        msg['_qa_id']=meta['ID']
        messages.append(msg)
    return messages

def message_wait(count):
    for _ in range(40):
        ms=capture_messages()
        if len(ms)>=count:
            assert len(ms)==count, f"Expected {count} customer messages, got {len(ms)}"
            return ms
        time.sleep(.5)
    raise AssertionError(f"Expected {count} captured customer messages")


def assert_clean_page(page,label):
    text=page.title()+" "+page.locator("body").inner_text()
    assert not re.search(r'SolidInvoice|SolidWorx|Julian Zett|Unsplash',text,re.I), "Old brand in "+label
    assert all('solidinvoice.co' not in (a or '') for a in page.locator("a").evaluate_all("(els)=>els.map(e=>e.getAttribute('href'))")), "Old link in "+label
def mail_for(address):
    for _ in range(40):
        metas=requests.get("http://127.0.0.1:8025/api/v1/messages",timeout=8).json().get("messages") or []
        messages=[]
        for meta in metas:
            msg=requests.get("http://127.0.0.1:8025/api/v1/message/"+meta["ID"],timeout=8).json()
            if address in json.dumps(msg.get("To",meta.get("To",[]))): messages.append(msg)
        if messages: return messages
        time.sleep(.5)
    raise AssertionError("No synthetic auth message")
def auth_rehearsal():
    address='qa-brand-signup@example.invalid'
    ctx=browser.new_context(viewport={'width':390,'height':844})
    page=ctx.new_page()
    goto(page,'/signup')
    page.locator('a[href="/locale/'+LANG+'"]').click()
    page.wait_for_load_state("domcontentloaded")
    assert_clean_page(page,'signup')
    page.locator('#signup-email').fill(address)
    page.locator('#signup-company').fill('Synthetic Brand Signup')
    page.locator('form button').first.click()
    page.wait_for_load_state("domcontentloaded")
    msg=mail_for(address)[0]
    assert 'ZFacture' in body_of(msg) and not re.search(r'SolidInvoice|SolidWorx|Julian Zett|Unsplash',body_of(msg),re.I)
    match=re.search(r'https://quote\.example\.test/signup/verify[^\s<>"]+',html.unescape(msg.get("Text") or ""))
    assert match,'Verification link missing'
    link=match.group(0).rstrip('.')
    page.goto(link.replace('https://quote.example.test',ROOT),wait_until='domcontentloaded')
    assert_clean_page(page,'verification')
    pw=os.environ['QA_PASSWORD']
    page.locator('#signup-password').fill(pw)
    page.locator('#signup-confirm').fill(pw)
    page.locator('form button').first.click()
    page.wait_for_load_state("domcontentloaded")
    assert_clean_page(page,'verification complete')
    assert postgres("SELECT count(*) FROM users WHERE email='qa-brand-signup@example.invalid'")=='1'
    assert postgres("SELECT count(*) FROM companies WHERE name='Synthetic Brand Signup' AND access_status='pending'")=='1'
    goto(page,'/login')
    page.locator('input[name="_username"]').fill(address)
    page.locator('input[name="_password"]').fill(pw)
    page.locator('button[type="submit"]').click()
    page.wait_for_url(lambda u:'/login' not in u)
    assert_clean_page(page,'pending activation')
    capture_theme_screen(page,'pending-activation')
    ctx.close()
    # Recover password of the newly verified synthetic account in a clean session.
    ctx=browser.new_context(viewport={'width':390,'height':844})
    page=ctx.new_page()
    goto(page,'/login')
    page.locator('a[href="/locale/'+LANG+'"]').click()
    page.wait_for_load_state('domcontentloaded')
    goto(page,'/forgot-password')
    assert_clean_page(page,'password request')
    page.locator('form input[type=email]').fill(address)
    page.locator('form button[type=submit]').click()
    page.wait_for_load_state("domcontentloaded")
    for _ in range(40):
        messages=mail_for(address)
        reset=next((m for m in messages if 'forgot-password/recover' in body_of(m)),None)
        if reset: break
        time.sleep(.5)
    assert reset,'Reset mail missing'
    assert not re.search(r'SolidInvoice|SolidWorx|Julian Zett|Unsplash',body_of(reset),re.I)
    assert 'ZFacture' in body_of(reset),'Auth reset header missing ZFacture'
    link=re.search(r'https://quote\.example\.test/forgot-password/recover[^\s<>"]+',html.unescape(reset['Text'])).group(0)
    page.goto(link.replace('https://quote.example.test',ROOT),wait_until='domcontentloaded')
    assert_clean_page(page,'password recovery')
    assert page.evaluate("getComputedStyle(document.body).backgroundColor")=='rgb(245, 243, 239)'
    # Screenshot only public page before password, never capture private token/hash.
    ctx.close()
    record('Actual localized signup verification, pending activation and password recovery emails contain no old brand',True)
    # Elevate ONLY the disposable, freshly-created synthetic QA account after its pending state was verified.
    # No subscription action or activation is performed; only inspect the owner page.
    result=postgres("UPDATE users SET roles='[\"ROLE_PLATFORM_OWNER\"]' WHERE email='qa-brand-signup@example.invalid' RETURNING email")
    assert result==address
    owner_ctx=browser.new_context(viewport={'width':1280,'height':900})
    owner=owner_ctx.new_page()
    goto(owner,'/login')
    owner.locator('input[name="_username"]').fill(address)
    owner.locator('input[name="_password"]').fill(pw)
    owner.locator('button[type="submit"]').click()
    owner.wait_for_url(lambda u:'/login' not in u)
    goto(owner,'/platform/access')
    capture_theme_screen(owner,'platform-owner-access')
    assert_clean_page(owner,'synthetic platform owner administration')
    assert postgres("SELECT count(*) FROM companies WHERE name='Synthetic Brand Signup' AND access_status='pending'")=='1'
    owner_ctx.close()
    record('Owner-only platform access appears in premium design without subscription changes',True)

def body_of(message):
    return html.unescape((message.get("HTML") or "")+" "+(message.get("Text") or "")+" "+(message.get("Subject") or ""))

def message_pdf(message):
    raw=requests.get("http://127.0.0.1:8025/api/v1/message/"+message['_qa_id']+"/raw",timeout=10)
    raw.raise_for_status()
    mail=email.message_from_bytes(raw.content,policy=email.policy.default)
    pdfs=[part.get_payload(decode=True) for part in mail.walk() if part.get_content_type()=='application/pdf' or str(part.get_filename()).lower().endswith('.pdf')]
    assert len(pdfs)==1
    pdf=pdfs[0]; assert pdf.startswith(b'%PDF-')
    idx=len(list(OUT.glob('document-*.pdf')))+1
    path=OUT/f'document-{idx}.pdf'; path.write_bytes(pdf)
    images=subprocess.check_output(['pdfimages','-list',str(path)],text=True)
    if idx<=2: assert re.search(r'^\s*1\s+\d+\s+image\s+',images,re.M), 'Company logo absent in document '+str(idx)+': '+images
    print('PDF EMBEDDED IMAGES '+str(idx)+' '+images.replace('\n',' | '),flush=True)
    txt=subprocess.check_output(['pdftotext','-layout',str(path),'-'],text=True)
    assert re.search(r'229[,.]95' if idx<=2 else r'129[,.]95|229[,.]95',txt), f'Expected financial amount in PDF {idx}: '+txt
    assert len(txt.strip())>75
    assert not re.search(r'SolidInvoice|SolidWorx|Julian Zett|Unsplash',txt,re.I), 'Old wording on PDF '+str(idx)
    assert not re.search(r'SolidInvoice|SolidWorx|Julian Zett|Unsplash',body_of(message),re.I), 'Old wording in captured billing email '+str(idx)
    print('PDF CONTENT '+LANG+' '+str(idx)+' '+txt[:1800].replace('\n',' | '),flush=True)
    subprocess.run(['pdftoppm','-f','1','-l','1','-scale-to','500','-png','-singlefile',str(path),str(path.with_suffix(''))],check=True)

    # Render the exact received HTML at desktop and mobile widths, without loading remote content.
    for width in (320,390,1280):
        ep=browser.new_page(viewport={'width':width,'height':900},is_mobile=(width==390),device_scale_factor=1)
        ep.route('**/*',lambda route: route.abort())
        ep.set_content(message['HTML'],wait_until='domcontentloaded')
        sw=ep.evaluate('document.documentElement.scrollWidth')
        ep.screenshot(path=str(OUT/f'email-{idx}-{width}.png'),full_page=True)
        if idx==1:
            link=re.search(r'https://quote\.example\.test/quote-response\?lang='+LANG+r'#[A-Za-z0-9_-]+',html.unescape(message['HTML'])).group(0)
            assert link in message['Text'], 'Exact complete signed link absent from plain text'
            hrefs=ep.locator('body a').evaluate_all('(els)=>els.map(e=>e.getAttribute("href"))')
            assert link in hrefs and link not in ep.locator('body').inner_text(), 'Raw token visible or href altered'
        if sw>width+3:
            details=ep.evaluate('''() => [...document.querySelectorAll('body *')].map(e=>({tag:e.tagName,cls:e.className,w:Math.round(e.getBoundingClientRect().width),right:Math.round(e.getBoundingClientRect().right),textLength:(e.innerText||'').length})).filter(x=>x.right>innerWidth+5).slice(0,14)''')
            print('EMAIL WIDTH DETAILS '+json.dumps(details),flush=True)
        assert sw<=width+3, 'Email width overflow: '+str(sw)+' at '+str(width)
        ep.close()
    record('Actual received email '+str(idx)+' rendered 320/390/1280 without overflow',True)
    return True

def setup_logo(page):
    logo=Image.new('RGB',(400,150),'#EC148A')
    draw=ImageDraw.Draw(logo)
    draw.rectangle((12,12,388,138),outline='white',width=5)
    draw.text((70,62),'SYNTHETIC QA LOGO',fill='white')
    logo_path=OUT/'logo.png'; logo.save(logo_path)
    product=Image.new('RGB',(400,300),'#005AA8')
    draw=ImageDraw.Draw(product); draw.rectangle((100,65,300,250),fill='#FDFDFD'); draw.text((130,125),'QA SHIRT',fill='#005AA8')
    product.save(OUT/'product.png')
    goto(page,'/settings?section=system')
    field=page.locator('input[type=file][name$="[logo]"]')
    expect(field).to_be_visible()
    field.set_input_files(str(logo_path))
    page.locator('form:has(input[type=file][name$="[logo]"]) button.btn-save').click()
    page.wait_for_timeout(1800)
    goto(page,'/settings?section=system')
    record('Synthetic company logo uploaded through settings form',True)


def capture_theme_screen(page,label):
    for width in (390,1280):
        page.set_viewport_size({'width':width,'height':900})
        page.wait_for_timeout(250)
        check_layout(page,label)
        assert page.evaluate("document.documentElement.dataset.zfactureEdition")=='customer'
        assert page.evaluate("getComputedStyle(document.body).getPropertyValue('--tblr-primary').trim()")=='#205d55'
        page.screenshot(path=str(OUT/(label+'-'+str(width)+'.png')),full_page=True)
    page.set_viewport_size({'width':1280,'height':900})

def setup_tax_and_product(page):
    goto(page,"/products/add")
    page.locator('input[name$="[name]"]').first.fill(PRODUCT)
    page.locator('input[name$="[sku]"]').fill("QA-PAM-PRINT-001")
    page.locator('input[name$="[price]"]').fill("100")
    page.locator('input[name$="[purchaseCost]"]').fill("40")
    page.locator('input[type=file][name$="[imageFile]"]').set_input_files(str(OUT/'product.png'))
    page.locator('input[name$="[category]"]').fill("Impression textile")
    page.locator('input[name$="[size]"]').fill("M")
    page.locator('input[name$="[colour]"]').fill("Noir")
    page.locator('textarea[name$="[description]"]').fill("Chandail avec impression personnalisee — test")
    page.locator('form:has(input[name$="[sku]"]) button[type="submit"]:visible').click()
    page.wait_for_url("**/products",timeout=15000)
    expect(page.get_by_text(PRODUCT,exact=False).first).to_be_visible(timeout=10000)
    record("Product created before tax configuration",True)
    edit_path=page.locator('a[href*="/products/edit/"]').first.get_attribute("href")
    goto(page,"/tax/rates")
    page.locator('#canadian_tax_preset').select_option('QC')
    page.locator('form[action="/tax/rates/presets/canada"] button[type="submit"]').click()
    page.wait_for_url("**/tax/rates")
    assert postgres("SELECT count(*) FROM tax_rates WHERE abs(rate-5)<0.0001 OR abs(rate-9.975)<0.0001")=="2"
    record("Quebec TPS/TVQ preset applied through browser",True)
    response=page.goto(ROOT+"/products/add",wait_until="domcontentloaded")
    add_status=response.status
    response=page.goto(ROOT+edit_path,wait_until="domcontentloaded")
    edit_status=response.status
    if add_status==200 and edit_status==200:
        capture_theme_screen(page,'product-edit')
        for field,pattern in [('defaultTax',r'TPS|GST'),('secondaryTax',r'TVQ|QST')]:
            options=page.locator(f'select[name$="[{field}]"] option')
            matches=[o.get_attribute('value') for o in options.all() if re.search(pattern,o.inner_text(),re.I) and o.get_attribute('value')]
            assert matches,f"No configured {field}"
            page.locator(f'select[name$="[{field}]"]').select_option(matches[0])
        page.locator('form:has(input[name$="[sku]"]) button[type="submit"]:visible').click()
        page.wait_for_url("**/products",timeout=15000)
        record("Product add/edit with both configured taxes accessible",True)
    else:
        subprocess.run(["docker","logs","--tail","100","mobile-app"],check=False)
        record("Product add/edit with configured taxes",False,f"add HTTP {add_status}; edit HTTP {edit_status}")
        # Isolated fixture only: continue validating downstream behavior.
        result=postgres("UPDATE products p SET default_tax_id=(SELECT id FROM tax_rates WHERE company_id=p.company_id AND abs(rate-5)<0.0001 LIMIT 1), secondary_tax_id=(SELECT id FROM tax_rates WHERE company_id=p.company_id AND abs(rate-9.975)<0.0001 LIMIT 1) WHERE sku='QA-PAM-PRINT-001' RETURNING (default_tax_id IS NOT NULL AND secondary_tax_id IS NOT NULL)")
        assert result.startswith("t")
        record("Disposable product tax fixture assigned to continue downstream; NOT merchant UI confirmation",True)

def setup_interac(page):
    goto(page,"/payments/methods?selectedGateway=interac_etransfer")
    form=page.locator('form:has(input[name$="[recipient_email]"])').first
    expect(form).to_be_visible(timeout=8000)
    form.locator('input[name$="[recipient_email]"]').fill(INTERAC)
    form.locator('textarea[name$="[instructions_'+LANG+']"]').fill(INSTRUCTION)
    show=form.locator('select[name$="[show_on_invoice]"]')
    if show.count():show.select_option("1")
    checkbox=form.locator('input[type="checkbox"][name$="[enabled]"]')
    if checkbox.count():checkbox.check()
    page.locator('button.btn-save[data-live-action-param="save"]').click()
    page.wait_for_url("**/payments/methods",timeout=15000)
    assert postgres("SELECT config->>'recipient_email' FROM payment_methods WHERE gateway_name='interac_etransfer'")==INTERAC
    record("Synthetic Interac instructions saved through merchant UI",True)

def setup_automation(page):
    goto(page,"/settings/automation")
    assert not page.locator('input[name="automatic_invoice"]').is_checked()
    assert not page.locator('input[name="automatic_receipt"]').is_checked()
    page.locator('input[name="automatic_invoice"]').check()
    page.locator('input[name="automatic_receipt"]').check()
    page.locator('select[name="email_locale"]').select_option(LANG)
    page.locator('form:has(input[name="automatic_invoice"]) button[type="submit"],form:has(input[name="automatic_invoice"]) button').first.click()
    page.wait_for_url("**/settings/automation")
    goto(page,"/settings/automation")
    assert page.locator('input[name="automatic_invoice"]').is_checked()
    assert page.locator('input[name="automatic_receipt"]').is_checked()
    record("Merchant explicitly enables automated FR/EN invoice and full-payment receipt",True)

def publish_shop(page):
    response=page.request.get(ROOT+"/shop/"+SLUG)
    assert response.status==404
    goto(page,"/storefront")
    page.locator('#storefront-enabled').check()
    page.locator('#storefront-slug').fill(SLUG)
    page.locator('#storefront-mode').select_option('shop')
    page.locator('#storefront-palette').select_option('navy')
    page.locator('#storefront-description').fill("Atelier d'impression QA; catalogue de demonstration.")
    page.locator('#storefront-email').fill("qa-public@example.invalid")
    page.locator('input[name="product_ids[]"]').first.check()
    page.locator('form:has(#storefront-enabled) button[type="submit"]').click()
    page.wait_for_url("**/storefront?saved=1")
    record("Storefront published with explicitly selected product only",True)

def storefront_request(guest):
    goto(guest,"/shop/"+SLUG+"?lang="+LANG)
    assert guest.locator('[data-published-product]').count()==1
    assert PRODUCT in guest.locator("body").inner_text()
    img=guest.locator('[data-published-product] img.product-image'); expect(img).to_be_visible(); img.scroll_into_view_if_needed()
    guest.wait_for_function("() => {const i=document.querySelector('[data-published-product] img.product-image'); return !!i && i.complete && i.naturalWidth>0}")
    assert guest.request.get(ROOT+img.get_attribute('src')).ok
    record('Uploaded product image displays and serves in public storefront',True)
    guest.locator('[data-published-product] summary').click()
    form=guest.locator('[data-published-product] form')
    form.locator('input[name="name"]').fill("QA Acheteur")
    form.locator('input[name="email"]').fill(BUYER)
    form.locator('input[name="phone"]').fill("5550101")
    form.locator('input[name="quantity"]').fill("2")
    form.locator('textarea[name="details"]').fill("Logo QA avant, impression blanche, deux chandails.")
    data=form.evaluate("e => Object.fromEntries(new FormData(e).entries())")
    action=form.get_attribute("action")
    form.locator('button[type="submit"]').click()
    guest.wait_for_url(lambda u:"sent=1" in u)
    replay=guest.request.post(ROOT+action,form=data)
    assert replay.ok
    assert postgres("SELECT count(*) FROM storefront_requests")=="1"
    assert postgres("SELECT status || ':' || quantity FROM storefront_requests")=="new:2"
    record("Guest adds customization; repeated request remains one inbox item",True)
    check_layout(guest,"storefront")
    guest.screenshot(path=str(OUT/"storefront-request-confirmation.png"),full_page=True)

def inbox_convert(page):
    goto(page,"/storefront/requests")
    item=page.locator('[data-storefront-request]')
    assert item.count()==1
    assert "QA Acheteur" in item.inner_text() and "Logo QA avant" in item.inner_text()
    form=item.locator('form:has(button[value="draft"])')
    token=form.locator('input[name="_token"]').get_attribute("value")
    route=form.get_attribute("action")
    form.locator('button[value="draft"]').click()
    page.wait_for_url("**/quotes/edit/**")
    quote_ulid=page.url.rstrip("/").split("/")[-1]
    replay=page.request.post(ROOT+route,form={"_token":token,"action":"draft"})
    assert replay.ok
    assert postgres("SELECT count(*) FROM quotes")=="1"
    assert postgres("SELECT status || ':' || total_amount || ':' || tax_amount FROM quotes")=="draft:22995:2995"
    assert postgres("SELECT count(*) FROM storefront_requests WHERE quote_id IS NOT NULL")=="1"
    capture_theme_screen(page,'quote-edit')
    record("Inbox conversion creates exactly one CAD draft quote ($200 + $29.95 taxes)",True)
    return quote_ulid

def send_quote(page,detail):
    goto(page,"/quotes/view/"+detail)
    assert PRODUCT in page.locator("body").inner_text()
    csrf=page.locator('#send-quote-modal input[name="_token"]').input_value()
    response=page.request.post(ROOT+"/quotes/action/send/"+detail,form={"_token":csrf,"email_locale":LANG})
    assert response.ok
    assert postgres("SELECT status FROM quotes")=="pending"
    msgs=message_wait(1)
    msg=msgs[0]
    found=re.search(r"https://quote\.example\.test/quote-response\?lang="+LANG+r"\#([A-Za-z0-9_-]+)",body_of(msg))
    assert found,"No private FR/EN response link in quote email"
    assert re.search("devis|soumission|quote",msg.get("Subject",""),re.I)
    assert message_pdf(msg),"Quote PDF not attached"
    record("Published FR/EN quote email with PDF and recipient-private response link captured locally",True)
    return found.group(1)

def accept_quote(guest,token,page,quote):
    goto(guest,"/quote-response?lang="+LANG+"#"+token)
    accept=guest.locator('button[name="intent"][value="accept"]')
    expect(accept).to_be_visible(timeout=15000)
    assert PRODUCT in guest.locator("body").inner_text()
    assert BUYER not in guest.locator("body").inner_text()
    assert re.search(r"229[,.]95",guest.locator("body").inner_text())
    check_layout(guest,"FR/EN response review")
    assert guest.evaluate("getComputedStyle(document.body).backgroundColor")=='rgb(245, 243, 239)'
    guest.screenshot(path=str(OUT/"quote-acceptance-review.png"),full_page=True)
    csrf=guest.locator('input[name="_token"]').input_value()
    accept.click()
    expect(guest.locator('[data-quote-response-stage="accepted"]')).to_be_visible()
    reply=guest.request.post(ROOT+"/quote-response?lang="+LANG,form={"_token":csrf,"intent":"accept","token":token})
    assert reply.ok and 'data-quote-response-stage="unavailable"' in reply.text()
    assert postgres("SELECT count(*) FROM invoices")== "1"
    assert postgres("SELECT status || ':' || balance_amount || ':' || total_amount FROM invoices")=="pending:22995:22995"
    assert postgres("SELECT automatic_invoice_delivery FROM quotes")=="sent"
    msgs=message_wait(2)
    invoice=next(m for m in msgs if re.search("facture|invoice",m.get("Subject",""),re.I))
    text=body_of(invoice)
    assert INTERAC in text and INSTRUCTION in text and re.search("Interac",text,re.I)
    number=postgres("SELECT invoice_id FROM invoices")
    assert number in text and re.search("229[,.]95",text)
    assert message_pdf(invoice),"Invoice PDF not attached"
    record("Guest accepts; replay rejected, one automatic FR/EN invoice PDF with synthetic Interac instructions",True)
    goto(page,"/quotes/view/"+quote)
    invoice_link=page.locator('a[href*="/invoices/view/"]:visible').first
    expect(invoice_link).to_be_visible()
    invoice_link.click()
    page.wait_for_url("**/invoices/view/**")
    return page.url.removeprefix(ROOT)

def payment_record(page,invoice_path,amount,reference):
    goto(page,invoice_path)
    pay=page.locator('a[href*="/payments/create/"]:visible').first
    expect(pay).to_be_visible()
    pay.click()
    method=page.locator("label.payment-method-card").filter(has_text=re.compile("Interac",re.I))
    expect(method).to_be_visible(timeout=10000)
    method.click()
    expect(method.locator('input[type="radio"]')).to_be_checked()
    page.locator('input[name="payment[amount]"]').fill(amount)
    page.locator('input[name="payment[reference]"]').fill(reference)
    if reference=='QA-INTERAC-100': capture_theme_screen(page,'record-payment')
    form=page.locator('form:has(button.btn-pay)')
    data=form.evaluate("e => Object.fromEntries(new FormData(e).entries())")
    action=form.get_attribute("action") or page.url.removeprefix(ROOT)
    page.locator('button.btn-pay[type="submit"]').click()
    page.wait_for_url(lambda u:"/payments/create/" not in u,timeout=15000)
    return action,data

def report(page,invoice):
    goto(page,invoice)
    expect(page.locator('[data-automatic-receipt-status="sent"]')).to_be_visible()
    page.screenshot(path=str(OUT/"paid-invoice.png"),full_page=True)
    goto(page,"/reports")
    body=page.locator("body").inner_text()
    assert re.search(r"200[,.]00|229[,.]95",body), "Expected synthetic transaction in report"
    check_layout(page,"reports")
    page.screenshot(path=str(OUT/"financial-report.png"),full_page=True)
    goto(page,"/dashboard")
    assert PRODUCT in page.locator("body").inner_text() or re.search(r"200[,.]00|229[,.]95",page.locator("body").inner_text())
    record("Paid invoice receipt status, financial report and dashboard visible",True)
    page.screenshot(path=str(OUT/"dashboard.png"),full_page=True)

with sync_playwright() as p:
    browser=p.chromium.launch(headless=True,**({"executable_path":os.environ["QA_CHROME"]} if os.getenv("QA_CHROME") else {}))
    merchant_context=browser.new_context(viewport={"width":1280,"height":900},locale="fr-CA")
    guest_context=browser.new_context(viewport={"width":390,"height":844},is_mobile=True,has_touch=True,locale="fr-CA")
    merchant=merchant_context.new_page()
    guest=guest_context.new_page()
    merchant.set_default_timeout(10000)
    guest.set_default_timeout(12000)
    try:
        login(merchant)
        company_setup(merchant)
        goto(merchant,"/locale/fr")
        setup_logo(merchant)
        setup_tax_and_product(merchant)
        setup_interac(merchant)
        setup_automation(merchant)
        publish_shop(merchant)
        storefront_request(guest)
        quote=inbox_convert(merchant)
        token=send_quote(merchant,quote)
        invoice=accept_quote(guest,token,merchant,quote)
        payment_record(merchant,invoice,"100","QA-INTERAC-100")
        assert postgres("SELECT status || ':' || balance_amount FROM invoices")=="pending:12995"
        assert postgres("SELECT count(*) FROM payments WHERE status='captured'")=="1"
        assert postgres("SELECT automatic_receipt_status IS NULL FROM invoices")=="t"
        assert len(capture_messages())==2
        record("Verified synthetic partial $100 payment: balance $129.95, no receipt sent",True)
        action,data=payment_record(merchant,invoice,"129.95","QA-INTERAC-12995")
        assert postgres("SELECT status || ':' || balance_amount || ':' || automatic_receipt_status FROM invoices")=="paid:0:sent"
        assert postgres("SELECT count(*) FROM payments WHERE status='captured'")=="2"
        messages=message_wait(3)
        receipt=next(m for m in messages if re.search("reçu|recu|receipt",m.get("Subject",""),re.I))
        assert message_pdf(receipt),"Automatic receipt PDF missing"
        assert re.search("129[,.]95",body_of(receipt))
        assert len([m for m in messages if re.search("reçu|recu|receipt",m.get("Subject",""),re.I)])==1
        replay=merchant.request.post(ROOT+action,form=data)
        assert replay.ok
        assert postgres("SELECT count(*) FROM payments WHERE status='captured'")=="2"
        assert len(capture_messages())==3
        record("Final synthetic payment settles invoice, one FR/EN receipt PDF, replay produces neither payment nor email",True)
        report(merchant,invoice)
        goto(merchant,"/locale/"+LANG)
        for path,label in [("/dashboard","dashboard-populated"),("/invoices/","invoice-list"),("/invoices/create","invoice-create"),("/quotes/","quote-list"),("/quotes/create","quote-create"),("/clients/","clients-list"),("/products","products-list"),("/reports","reports-populated"),("/settings","settings"),("/storefront","storefront-settings"),("/payments/","payments-list"),("/payments/methods","payment-methods")]:
            goto(merchant,path)
            capture_theme_screen(merchant,label)
            if label=='invoice-list':
                more=merchant.locator('.datagrid-more-btn').first
                if more.count():
                    more.scroll_into_view_if_needed()
                    more.click()
                    menu=merchant.locator('.datagrid-more-menu .dropdown-menu.show').first
                    expect(menu).to_be_visible()
                    merchant.screenshot(path=str(OUT/'invoice-row-actions-menu.png'),full_page=True)
                    confirm=menu.locator('button[data-bs-toggle="modal"]').first
                    if confirm.count():
                        confirm.click()
                        modal=merchant.locator('.modal.show').first
                        expect(modal).to_be_visible()
                        merchant.screenshot(path=str(OUT/'invoice-confirmation-modal.png'),full_page=True)
                        close=modal.locator('[data-bs-dismiss="modal"]').first
                        close.click()
                        expect(modal).not_to_be_visible()
                    else:
                        merchant.keyboard.press('Escape')
                    record('Invoice actions stay visible and confirmation modal opens without mutation',True)
        auth_rehearsal()
    except Exception as exc:
        record("Workflow halted",False,type(exc).__name__+": "+str(exc)[:700])
        # Synthetic screenshots only; never persist private signed links or cookies.
        merchant.screenshot(path=str(OUT/"merchant-failure.png"),full_page=True)
        try:
            print("SYNTHETIC MERCHANT VIEW",merchant.url,merchant.locator("body").inner_text(timeout=3000)[:1000],flush=True)
            print("SYNTHETIC GUEST VIEW",guest.url.split("#")[0],guest.locator("body").inner_text(timeout=3000)[:500],flush=True)
        except Exception: pass
        raise
    finally:
        (OUT/"pam-rehearsal.json").write_text(json.dumps(results,ensure_ascii=False,indent=2))
        browser.close()
sys.exit(0 if results and all(r["passed"] for r in results) else 1)
