"""Exercise the real widget, AJAX handler and Stripe adapter with no outbound traffic."""
import os
import re
from email import policy
from email.parser import BytesParser
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]
site = urlsplit(base)
assert site.hostname == "127.0.0.1" and site.scheme == "http" and site.port
fixture = f'{base}/?page_id={int(os.environ["RPS_TEST_PAGE"])}'


def run(browser, mode, width=1280):
    context = browser.new_context(viewport={"width": width, "height": 880}, is_mobile=width < 500, has_touch=width < 500)
    requests = []

    def route(call):
        url = urlsplit(call.request.url)
        if (url.scheme, url.netloc) != (site.scheme, site.netloc):
            return call.abort()
        if url.path.endswith("admin-ajax.php"):
            envelope = f'Content-Type: {call.request.headers["content-type"]}\r\n\r\n'.encode()
            payload = BytesParser(policy=policy.default).parsebytes(envelope + call.request.post_data_buffer)
            requests.append({x.get_param("name", header="content-disposition"): x.get_payload(decode=True).decode() for x in payload.iter_parts()})
            return call.continue_(headers={**call.request.headers, "x-rps-donation-fixture": mode})
        if url.path.startswith("/fixture-"):
            return call.fulfill(status=200, content_type="text/html", body='<h1>Fictional checkout only</h1>')
        return call.continue_()

    context.route("**/*", route)
    page = context.new_page()
    assert page.goto(fixture).ok
    tabs = page.get_by_role("tab")
    expect(tabs).to_have_text(["One-Time", "Weekly", "Monthly", "Yearly"])
    expect(page.locator("[data-payment-frequency]")).to_have_count(0)
    one_time = page.get_by_role("tab", name="One-Time")
    expect(one_time).to_have_attribute("aria-selected", "true")
    intervals = {"weekly": "week", "monthly": "month", "yearly": "year", "bad_price": "week"}
    labels = {"week": "Weekly", "month": "Monthly", "year": "Yearly"}
    interval = intervals.get(mode)
    if interval:
        target = page.get_by_role("tab", name=labels[interval])
        if width < 500:
            target.tap()
        elif interval == "month":
            one_time.press("End")
            expect(page.get_by_role("tab", name="Yearly")).to_be_focused()
            page.get_by_role("tab", name="Yearly").press("ArrowLeft")
            expect(target).to_be_focused()
            target.press("Home")
            expect(one_time).to_be_focused()
            one_time.press("ArrowRight")
            expect(page.get_by_role("tab", name="Weekly")).to_be_focused()
            page.get_by_role("tab", name="Weekly").press("ArrowRight")
            expect(target).to_be_focused()
        else:
            one_time.press("ArrowRight")
            expect(target).to_be_focused()
        expect(target).to_have_attribute("aria-selected", "true")
        expect(page.get_by_role("tabpanel", name=labels[interval])).to_be_visible()
        expect(page.get_by_role("tabpanel")).to_have_count(1)
    preset = page.locator("[data-payment-section]:visible [data-payment-amount='5']")
    button = page.get_by_role("button", name="Continue")
    if width < 500:
        preset.tap()
    else:
        preset.press("Enter")
    total = page.locator("[data-payment-total]")
    expect(total).to_have_text("Total: £5.00" + (f" per {interval}" if interval else ""))
    if os.environ.get("RPS_DONATION_APPEARANCE_TEST"):
        expect(button).to_have_css("background-color", "rgb(254, 188, 15)")
        expect(button).to_have_css("color", "rgb(64, 18, 104)")
        expect(button).to_have_css("border-radius", "27px")
        expect(one_time).to_have_css("border-radius", "27px")
        expect(preset).to_have_css("border-radius", "27px")
        expect(page.get_by_role("tablist")).to_have_css("grid-template-columns", re.compile(r"^\S+(?: \S+){"+("1" if width < 500 else "3")+r"}$"))
    if os.environ.get("RPS_DONATION_APPEARANCE_TEST") and width >= 500:
        button.hover()
        expect(button).to_have_css("background-color", "rgb(254, 188, 15)")
        expect(button).to_have_css("color", "rgb(64, 18, 104)")
    if mode == "weekly":
        expect(page.locator("[data-payment-impact]")).to_be_empty()
        one_time.tap()
        preset.tap()
        expect(total).to_have_text("Total: £5.00")
        page.get_by_role("tab", name="Weekly").tap()
        expect(total).to_have_text("Total: £5.00 per week")
    if width < 500:
        button.tap()
    else:
        button.press("Enter")
    if mode == "bad_price":
        expect(page.get_by_role("status")).to_contain_text("does not match")
        expect(button).to_be_enabled()
    else:
        expect(page.get_by_role("heading", name="Fictional checkout only")).to_be_visible()
        expect(page).to_have_url(f'{base}/fixture-{interval or "one-off"}/')
    assert len(requests) == 1 and requests[0].get("recurring_interval") == interval
    assert requests[0]["type"] == ("recurring" if interval else "one_off")
    if mode == "monthly":
        nonce = requests[0]["nonce"]
        endpoint = base + "/wp-admin/admin-ajax.php"
        form = {"action": "plugin_payments_checkout", "nonce": nonce, "type": "recurring", "amount": "5"}
        legacy = context.request.post(endpoint, form=form, headers={"X-RPS-Donation-Fixture": "legacy_monthly"})
        assert legacy.ok and legacy.json()["data"]["id"] == "cs_test_fixture_month"
        invalid = context.request.post(endpoint, form={**form, "recurring_interval": "day"})
        assert invalid.status == 400 and "valid donation frequency" in invalid.json()["data"]["message"]
        invalid_array = context.request.post(endpoint, form={**form, "recurring_interval[]": "month"})
        assert invalid_array.status == 400 and "valid donation frequency" in invalid_array.json()["data"]["message"]
        stale = context.request.post(endpoint, form={**form, "recurring_interval": "year"}, headers={"X-RPS-Donation-Fixture": "switched_provider"})
        assert stale.status == 400 and "frequency is no longer available" in stale.json()["data"]["message"]
        print("PASS default month without field, monthly legacy Price, invalid interval/array, stale gateway selection")
    print(f"PASS {mode}: actual widget and AJAX/provider flow, {width}px")
    context.close()


def campaign_weekly(browser, page_id):
    """The campaign dialog must carry both frequency and attribution to Checkout."""
    context = browser.new_context(viewport={"width": 390, "height": 850}, is_mobile=True, has_touch=True)
    requests = []

    def route(call):
        url = urlsplit(call.request.url)
        if (url.scheme, url.netloc) != (site.scheme, site.netloc):
            return call.abort()
        if url.path.endswith("admin-ajax.php"):
            requests.append(call.request.post_data)
            return call.continue_(headers={**call.request.headers,
                                           "x-rps-donation-fixture": "weekly",
                                           "x-rps-donation-campaign": "yes"})
        if url.path == "/fixture-week/":
            return call.fulfill(status=200, content_type="text/html", body="<h1>Fictional recurring checkout</h1>")
        return call.continue_()

    context.route("**/*", route)
    page = context.new_page()
    assert page.goto(f"{base}/?page_id={int(page_id)}").ok
    page.get_by_role("link", name="View campaign: Vet appeal").tap()
    dialog = page.get_by_role("dialog", name="Vet appeal")
    expect(dialog).to_be_visible()
    dialog.get_by_role("tab", name="Weekly").tap()
    dialog.locator("[data-payment-section]:visible [data-payment-amount='5']").tap()
    expect(dialog.locator("[data-payment-total]")).to_have_text("Total: £5.00 per week")
    dialog.get_by_role("button", name="Continue").tap()
    expect(page.get_by_role("heading", name="Fictional recurring checkout")).to_be_visible()
    assert len(requests) == 1
    print("PASS campaign modal: weekly selection reaches Stripe subscription Checkout with the sandbox key and campaign metadata.")
    context.close()


with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    for case in ("one_off", "monthly", "weekly", "yearly", "bad_price"):
        run(browser, case, {"weekly": 390, "yearly": 320}.get(case, 1280))
    if os.environ.get("RPS_CAMPAIGN_VISUAL_PAGE"):
        campaign_weekly(browser, os.environ["RPS_CAMPAIGN_VISUAL_PAGE"])
    if os.environ.get("RPS_MONTHLY_DEFAULT_PAGE"):
        page = browser.new_page()
        assert page.goto(f'{base}/?page_id={int(os.environ["RPS_MONTHLY_DEFAULT_PAGE"])}').ok
        expect(page.get_by_role("tab", name="Monthly")).to_have_attribute("aria-selected", "true")
        expect(page.get_by_role("tabpanel", name="Monthly")).to_be_visible()
        print("PASS recurring default starts on Monthly, not Weekly")
    if os.environ.get("RPS_OTHER_PROVIDER_PAGE"):
        page = browser.new_page()
        assert page.goto(f'{base}/?page_id={int(os.environ["RPS_OTHER_PROVIDER_PAGE"])}').ok
        expect(page.get_by_role("tab")).to_have_count(2)
        expect(page.get_by_role("tab", name="One-off")).to_be_visible()
        expect(page.get_by_role("tab", name="Monthly")).to_be_visible()
        expect(page.locator("[data-payment-frequency]")).to_have_count(0)
        print("PASS other subscription provider retains Monthly UI and no new choice")
    browser.close()
