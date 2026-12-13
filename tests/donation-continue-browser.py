"""Test a disposable local WordPress donation page without contacting Stripe."""
import os
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]
site = urlsplit(base)
assert site.hostname == "127.0.0.1" and site.scheme == "http" and site.port
fixture = f'{base}/?page_id={int(os.environ["RPS_TEST_PAGE"])}'
source = Path(__file__).parents[1] / "assets/js/payments.js"
baseline = os.environ.get("RPS_BASELINE")

def run(browser, case, width=1280):
    cx = browser.new_context(viewport={"width":width,"height":880}, is_mobile=width<500, has_touch=width<500)
    calls = []
    def route(req):
        u=urlsplit(req.request.url)
        if (u.scheme,u.netloc)!=(site.scheme,site.netloc): return req.abort()
        if u.path.endswith("payments.js") and case in ("late","missing"):
            return req.fulfill(status=200,content_type="text/javascript",body="// delayed by fixture")
        if u.path.endswith("payments.js") and baseline:
            return req.fulfill(status=200,content_type="text/javascript",body=Path(baseline).read_text())
        if u.path.endswith("admin-ajax.php"):
            calls.append(req.request.post_data)
            assert "plugin_payments_checkout" in calls[-1]
            if case == "stale": return req.fulfill(status=403,body="-1")
            if len(calls) == 1: return req.fulfill(status=400,json={"success":False,"data":{"message":"Fixture: checkout configuration rejected."}})
            return req.fulfill(json={"success":True,"data":{"url":base+"/fixture-checkout"}})
        if u.path == "/fixture-checkout":
            return req.fulfill(status=200,content_type="text/html",body="<h1>Fictional checkout only</h1>")
        return req.continue_()

    cx.route("**/*",route)
    page=cx.new_page()
    assert page.goto(fixture).ok
    widget=page.locator(".plugin-payments-widget")
    button=widget.locator("[data-payment-continue]")
    status=widget.locator("[data-payment-error]")
    expect(button).to_be_disabled()
    presets=widget.locator("[data-payment-section]:visible [data-payment-amount]")
    if case in ("late","missing"):
        page.add_script_tag(content=("window.PluginPayments = undefined;\n" if case=="missing" else "")+(Path(baseline) if baseline else source).read_text())
    def activate(control):
        if width<500: control.tap()
        else: control.focus(); control.press("Enter")
    activate(presets.first)
    if baseline and case=="late":
        assert button.is_disabled(), "Baseline should stay disabled after late loading"
        print(f"Reproduced no response with late script loading at {width}px.",flush=True)
        cx.close()
        return
    expect(button).to_be_enabled()
    activate(button)
    if baseline:
        expect(button).to_be_enabled()
        assert calls and status.inner_text()=="", "Baseline should erase provider message"
        print("Reproduced lost checkout error in v15.3.16.",flush=True)
    elif case=="missing":
        expect(status).to_contain_text("temporarily unavailable")
        assert not calls
    elif case=="stale":
        expect(status).to_contain_text("Refresh this page")
        expect(button).to_be_enabled()
    else:
        expect(status).to_contain_text("Fixture: checkout configuration rejected.")
        expect(button).to_be_enabled()
        activate(button)
        expect(page.get_by_role("heading",name="Fictional checkout only")).to_be_visible()
        assert len(calls)==2
    print(f"PASS: {case}, {width}px, {'original' if baseline else 'candidate'}.",flush=True)
    cx.close()

with sync_playwright() as pw:
    browser=pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    for case in (("failure","late") if baseline else ("failure","stale","missing","late")):
        run(browser,case,390 if case=="late" else 1280)
    browser.close()
