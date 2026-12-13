"""Exercise returning to the real donation widget on the originating local WordPress page."""
import os
import re
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]
site = urlsplit(base)
assert site.hostname == "127.0.0.1" and site.scheme == "http" and site.port
origin = f'{base}/?page_id={int(os.environ["RPS_TEST_PAGE"])}&utm_source=fixture'

with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    for mode, state, text in [
        ("paid", "paid", "Stripe confirmed your test donation"),
        ("paid_weekly", "paid", "Stripe confirmed your test donation"),
        ("incomplete", "incomplete", "Checkout was not completed"),
        ("expired", "expired", "Checkout expired"),
        ("pending", "pending", "still being processed"),
        ("failed", "failed", "didn’t go through"),
        ("mismatch", "unverified", "couldn’t confirm"),
        ("unverified", "unverified", "couldn’t confirm"),
    ]:
        width = 390 if mode in ("paid_weekly", "incomplete", "failed") else 1440
        ctx = browser.new_context(viewport={"width": width, "height": 850}, is_mobile=width == 390,
                                  has_touch=width == 390, extra_http_headers={"X-RPS-Return-Status": mode})

        def route(call):
            url = urlsplit(call.request.url)
            if (url.scheme, url.netloc) != (site.scheme, site.netloc):
                return call.abort()
            if url.path == "/fixture-stripe/":
                target = parse_qs(url.query)["next"][0]
                assert urlsplit(target).netloc == site.netloc
            return call.continue_()

        ctx.route("**/*", route)
        page = ctx.new_page()
        assert page.goto(origin).ok
        widgets = page.locator(".plugin-payments-widget")
        expect(widgets).to_have_count(2)
        second = widgets.nth(1)
        if mode == "paid_weekly":
            second.get_by_role("tab", name="Weekly", exact=True).tap()
        button = second.locator('[data-payment-section]:visible [data-payment-amount="5"]')
        if width == 390:
            button.tap()
            second.locator("[data-payment-continue]").tap()
        else:
            button.press("Enter")
            second.locator("[data-payment-continue]").press("Enter")
        feedback = second.locator("[data-result-state]")
        expect(feedback).to_have_attribute("data-result-state", state, timeout=12000)
        expect(feedback).to_contain_text(text)
        expect(feedback).to_be_focused()
        expect(widgets.nth(0).locator("[data-result-state]")).to_have_count(0)
        assert "utm_source=fixture" in page.url and "page_id=" in page.url
        expect(page).not_to_have_url(re.compile("rps_donation_return="))
        assert all(x not in page.content() for x in ("not-for-display@example.invalid", "Private failure details"))
        ctx.close()
        print(f"PASS {mode}: verified feedback on the original page and correct widget at {width}px")
    context = browser.new_context()
    page = context.new_page()
    page.goto(origin + "&rps_donation_return=" + "0"*48 + "&paid=1")
    expect(page.locator("[data-result-state]")).to_have_attribute("data-result-state", "unverified")
    expect(page.locator('[data-result-state="paid"]')).to_have_count(0)
    print("PASS an unknown browser return never claims payment")
    browser.close()
