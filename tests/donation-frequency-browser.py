"""Exercise the real widget, AJAX handler and Stripe adapter with no outbound traffic."""
import os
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
    recurring = page.get_by_role("tab", name="Regular")
    frequency = page.get_by_label("Donation frequency")
    expect(frequency).to_be_hidden()
    intervals = {"weekly": "week", "monthly": "month", "yearly": "year", "bad_price": "week"}
    interval = intervals.get(mode)
    if interval:
        if width < 500:
            recurring.tap()
        else:
            page.get_by_role("tab", name="One-off").press("ArrowRight")
            expect(recurring).to_be_focused()
        expect(frequency).to_have_value("month")
        expect(frequency.locator("option")).to_have_text(["Weekly", "Monthly", "Yearly"])
        frequency.select_option(interval)
    preset = page.locator("[data-payment-section]:visible [data-payment-amount='5']")
    button = page.get_by_role("button", name="Continue")
    if width < 500:
        preset.tap()
    else:
        preset.press("Enter")
    total = page.locator("[data-payment-total]")
    expect(total).to_have_text("Total: £5.00" + (f" per {interval}" if interval else ""))
    if mode == "weekly":
        page.get_by_role("tab", name="One-off").tap()
        preset.tap()
        expect(frequency).to_be_hidden()
        expect(total).to_have_text("Total: £5.00")
        recurring.tap()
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
    if mode == "monthly":
        nonce = requests[0]["nonce"]
        endpoint = base + "/wp-admin/admin-ajax.php"
        form = {"action": "plugin_payments_checkout", "nonce": nonce, "type": "recurring", "amount": "5"}
        legacy = context.request.post(endpoint, form=form, headers={"X-RPS-Donation-Fixture": "legacy_monthly"})
        assert legacy.ok and legacy.json()["data"]["id"] == "cs_fixture_month"
        invalid = context.request.post(endpoint, form={**form, "recurring_interval": "day"})
        assert invalid.status == 400 and "valid donation frequency" in invalid.json()["data"]["message"]
        invalid_array = context.request.post(endpoint, form={**form, "recurring_interval[]": "month"})
        assert invalid_array.status == 400 and "valid donation frequency" in invalid_array.json()["data"]["message"]
        stale = context.request.post(endpoint, form={**form, "recurring_interval": "year"}, headers={"X-RPS-Donation-Fixture": "switched_provider"})
        assert stale.status == 400 and "frequency is no longer available" in stale.json()["data"]["message"]
        print("PASS default month without field, monthly legacy Price, invalid interval/array, stale gateway selection")
    print(f"PASS {mode}: actual widget and AJAX/provider flow, {width}px")
    context.close()


with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    for case in ("one_off", "monthly", "weekly", "yearly", "bad_price"):
        run(browser, case, 390 if case in ("weekly", "yearly") else 1280)
    if os.environ.get("RPS_OTHER_PROVIDER_PAGE"):
        page = browser.new_page()
        assert page.goto(f'{base}/?page_id={int(os.environ["RPS_OTHER_PROVIDER_PAGE"])}').ok
        expect(page.get_by_role("tab", name="Monthly")).to_be_visible()
        expect(page.locator("[data-payment-frequency]")).to_have_count(0)
        print("PASS other subscription provider retains Monthly UI and no new choice")
    browser.close()
