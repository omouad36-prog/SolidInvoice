"""Browser QA of the exact ZFacture release, entirely within an ephemeral CI environment."""
import json, os, re, subprocess, pathlib, sys
from playwright.sync_api import sync_playwright, expect
ROOT = "http://127.0.0.1:8765"
OUT = pathlib.Path("qa-results")
OUT.mkdir(exist_ok=True)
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
    page.locator('input[name$="[name]"]').fill("Mobile QA Workspace")
    submit=page.get_by_role("button",name=re.compile("Créer l.entreprise|Create Company",re.I))
    submit.click()
    page.wait_for_url(lambda u: "/create-company" not in u)
    # Provision access ONLY for the synthetic workspace in the disposable CI database.
    psql=subprocess.run(["docker","exec","mobile-db","psql","-U","solidinvoice","-d","solidinvoice","-v","ON_ERROR_STOP=1","-Atc",
        "UPDATE companies SET access_status='active', access_activated_at=now(), access_expires_at=now()+interval '12 months', access_is_pilot=true WHERE name='Mobile QA Workspace' RETURNING name"], check=True, text=True, capture_output=True)
    assert "Mobile QA Workspace" in psql.stdout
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

def make_client(page):
    global client_id
    goto(page,"/clients/add")
    page.locator('form.client-form input[name$="[name]"]').first.fill("Mobile QA Client")
    phone=page.locator('form.client-form input[name$="[phone]"]').first
    if phone.count(): phone.fill("5145550101")
    first=page.locator('form.client-form input[name$="[firstName]"]').first
    if first.count()==0:
        page.locator('#client-contacts-collection .add-item-btn').click()
    first.fill("Mobile")
    page.locator('form.client-form input[name$="[lastName]"]').first.fill("Tester")
    page.locator('form.client-form input[name$="[email]"]').first.fill("client@example.invalid")
    page.locator('form.client-form button[type="submit"]').click()
    page.wait_for_url("**/clients/view/**", timeout=15000)
    client_id=page.url.rstrip("/").split("/")[-1]
    assert "Mobile QA Client" in page.locator("body").inner_text()
    return "Saved synthetic client with contact"

def make_product(page):
    goto(page,"/products/add")
    page.locator('input[name$="[name]"]').first.fill("Mobile QA Product")
    page.locator('input[name$="[sku]"]').fill("MOBILE-QA-1")
    page.locator('input[name$="[price]"]').fill("100")
    page.locator('input[name$="[purchaseCost]"]').fill("40")
    page.locator('form:has(input[name$="[sku]"]) button[type="submit"]:visible').click()
    page.wait_for_url("**/products",timeout=15000)
    expect(page.get_by_text("Mobile QA Product",exact=False).first).to_be_visible(timeout=10000)
    return "Saved CAD product, SKU and cost"

def make_bill(page, kind):
    global invoice_url, quote_url
    assert client_id, "Client creation prerequisite not fulfilled"
    goto(page,f"/{kind}/create/{client_id}")
    check_layout(page,kind+"-create")
    recipients=page.locator('.selected-client-contacts input[type="checkbox"]')
    assert recipients.count()>0 and recipients.first.is_checked(),"Preselected client's contact must be checked on initial load"
    selector=page.locator('select[data-model="norender|selectedProductId"]')
    expect(selector).to_be_visible(timeout=6000)
    selector.select_option(index=1)
    page.locator('button[data-live-action-param="addSelectedProduct"]').click()
    page.wait_for_function("""() => [...document.querySelectorAll('input')].some(e => e.value.includes('Mobile QA Product'))""")
    assert recipients.first.is_checked(),"Preselected recipient must remain checked after adding a product"
    # Save a published invoice without email, and a draft quote. All disposable data.
    if kind=="invoices":
        page.locator('.save-button-group .dropdown-toggle').click()
        page.locator('button[data-live-action-param^="savePublish"]').click()
    else:
        page.locator('.save-button-group .btn-save-primary').click()
    page.wait_for_url(f"**/{kind}/view/**",timeout=20000)
    expect(page.get_by_text("Mobile QA Product",exact=False).first).to_be_visible(timeout=6000)
    if kind=="invoices": invoice_url=page.url.removeprefix(ROOT)
    else: quote_url=page.url.removeprefix(ROOT)
    return "Saved using reusable product"

def payment_check(page):
    assert invoice_url, "Invoice creation prerequisite not fulfilled"
    goto(page,invoice_url)
    trigger=page.locator('button[data-bs-toggle="modal"][data-bs-target="#send-reminder-modal"]').first
    expect(trigger).to_be_visible()
    trigger.scroll_into_view_if_needed()
    page.wait_for_timeout(350)
    hit=trigger.evaluate("""e => {const r=e.getBoundingClientRect(); const hit=document.elementFromPoint(r.x+r.width/2,r.y+r.height/2);return {target:e.innerText,hit:hit?.closest('button,a')?.innerText,matched:e.contains(hit),r:{x:r.x,y:r.y,w:r.width,h:r.height}}}""")
    print("PAYMENT_HIT",json.dumps(hit,ensure_ascii=False),flush=True)
    assert hit["matched"],"Payment request button obstructed on mobile: " + str(hit)
    trigger.tap()
    dialog=page.locator("#send-reminder-modal")
    expect(dialog).to_be_visible(timeout=8000)
    selector=dialog.locator('select[name="email_locale"]')
    expect(selector).to_be_visible()
    selector.select_option("en")
    selector.select_option("fr")
    assert selector.input_value()=="fr"
    dialog.locator('button[data-bs-dismiss="modal"]').last.click()
    expect(dialog).to_be_hidden()
    pay=page.locator('a[href*="/payments/create/"]').first
    expect(pay).to_be_visible()
    pay.click()
    method=page.locator("label.payment-method-card").filter(has_text=re.compile("Interac",re.I))
    expect(method).to_be_visible(timeout=10000)
    method.click()
    expect(method.locator('input[type="radio"]')).to_be_checked()
    page.locator('input[name="payment[amount]"]').fill("25")
    page.locator('input[name="payment[reference]"]').fill("QA-OFFLINE-25")
    capture=page.locator('input[name="payment[capture_online]"]')
    assert capture.count()==0 or not capture.is_checked(),"Offline method must not initiate online capture"
    page.locator('button.btn-pay[type="submit"]').click()
    page.wait_for_url(lambda u: "/payments/create/" not in u,timeout=15000)
    goto(page,invoice_url)
    assert re.search(r"75[,.]00",page.locator("body").inner_text()), "Partial offline payment did not reduce the balance to CAD 75"
    return "Language selector works; synthetic $25 Interac payment recorded with $75 remaining"

def customer_edition_check(page):
    for path in ['/api/docs','/api/invoices','/profile/api','/profile/connected-apps','/notifications/integrations','/_mcp','/.well-known/api-catalog','/oauth/authorize','/install']:
        goto(page,path,404)
    for path in ['/dashboard','/profile','/profile/notifications','/settings','/payments/methods']:
        goto(page,path)
        assert page.locator('a[href="/profile/api"], a[href="/profile/connected-apps"], a[href="/notifications/integrations"]').count()==0, "Developer menu entry still shown"
    expect(page.locator('[data-gateway="interac_etransfer"]')).to_be_visible()
    assert page.locator('[data-gateway="stripe_checkout"],[data-gateway="paypal_express_checkout"]').count()==0
    goto(page,'/payments/methods?selectedGateway=stripe_checkout',404)
    return "API, MCP, integration and installer routes unavailable; manual payment methods remain"

def choose_language(page, dialog_id):
    trigger=page.locator(f'[data-bs-target="#{dialog_id}"]:visible').first
    expect(trigger).to_be_visible()
    trigger.click()
    dialog=page.locator('#'+dialog_id)
    expect(dialog).to_be_visible()
    selector=dialog.locator('select[name="email_locale"]')
    expect(selector).to_be_visible()
    for code in ["fr","en"]:
        selector.select_option(code)
        assert selector.input_value()==code
    # NO email submission in this QA.
    dismiss=dialog.locator('button[data-bs-dismiss="modal"]:visible').last
    dismiss.click()
    expect(dialog).to_be_hidden()

def all_languages(page, locale, width):
    page.set_viewport_size({"width":width,"height":900})
    goto(page,f"/locale/{locale}")
    goto(page,invoice_url)
    choose_language(page,"send-reminder-modal")
    choose_language(page,"send-invoice-modal")
    receipt=page.locator('form[action*="/send-receipt"] select[name="email_locale"]')
    expect(receipt.first).to_be_visible()
    for code in ["en","fr"]:
        receipt.first.select_option(code)
        assert receipt.first.input_value()==code
    goto(page,quote_url)
    if page.locator('[data-bs-target="#send-quote-modal"]:visible').count()==0:
        page.locator('.doc-view-header-actions .dropdown-toggle-split').click()
    choose_language(page,"send-quote-modal")
    for kind in ["invoices","quotes"]:
        goto(page,f"/{kind}/create/{client_id}")
        page.locator('.save-button-group .dropdown-toggle').click()
        for code in ["fr","en"]:
            expect(page.locator(f'button[data-live-action-param="saveSend"][data-live-email-locale-param="{code}"]:visible')).to_be_visible()
    return "Request Payment, Send Invoice, Send Quote, Receipt and Create Invoice/Quote bilingual controls visible and selectable"
    
with sync_playwright() as p:
    browser = p.chromium.launch(headless=True, **({"executable_path":os.environ["QA_CHROME"]} if os.getenv("QA_CHROME") else {}))
    context=browser.new_context(viewport={"width":390,"height":844},is_mobile=True,has_touch=True,locale="fr-CA",device_scale_factor=2)
    page=context.new_page()
    page.set_default_timeout(8000)
    try:
        test(page,"Synthetic login",lambda:login(page))
        assert results[-1]["passed"],"Synthetic login failed"
        test(page,"Synthetic active CAD workspace",lambda:company_setup(page))
        assert results[-1]["passed"],"Workspace setup failed"
        test(page,"Create synthetic client",lambda:make_client(page))
        test(page,"Create synthetic product",lambda:make_product(page))
        test(page,"Create pending invoice",lambda:make_bill(page,"invoices"))
        test(page,"Create draft quote",lambda:make_bill(page,"quotes"))
        test(page,"Record synthetic partial payment (no mail)",lambda:payment_check(page))
        for locale in ["fr","en"]:
            for width in [390,1280]:
                test(page,f"{locale} {width}px visible language choices",lambda locale=locale,width=width:all_languages(page,locale,width))
    finally:
        (OUT/"results.json").write_text(json.dumps(results,ensure_ascii=False,indent=2))
        print("RESULTS",sum(r["passed"] for r in results),"/",len(results),flush=True)
        browser.close()
sys.exit(0 if all(r["passed"] for r in results) else 1)
