"""Exercise the campaign gallery and signed Checkout result through offline WordPress."""
import os
import re
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]
site = urlsplit(base)
assert site.hostname == "127.0.0.1" and site.scheme == "http" and site.port
origin = f'{base}/?page_id={int(os.environ["RPS_TEST_PAGE"])}&utm_source=fixture'

with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    for width in (1440, 820, 390):
        mobile = width < 500
        context = browser.new_context(viewport={"width": width, "height": 850}, is_mobile=mobile,
            has_touch=mobile, extra_http_headers={"X-RPS-Return-Status":"paid"})
        def local(route):
            url = urlsplit(route.request.url)
            if (url.scheme, url.netloc) != (site.scheme, site.netloc): return route.abort()
            return route.continue_()
        context.route("**/*", local)
        page = context.new_page()
        assert page.goto(origin).ok
        standalone = page.locator(".plugin-payments-widget:not([data-payment-return-key^='gallery-'])")
        expect(standalone.get_by_role("heading",name="Vet Appeal")).to_be_visible()
        expect(standalone.locator(".plugin-payments-intro,.plugin-payments-subtitle,.plugin-payments-campaign-image,.plugin-payments-campaign-progress")).to_have_count(0)
        expect(standalone.locator("[data-payment-continue]")).to_be_visible()
        galleries = page.locator(".rps-campaign-gallery")
        expect(galleries).to_have_count(2)
        for gallery in (galleries.nth(0), galleries.nth(1)):
            expect(gallery.locator(".rps-campaign-card:visible")).to_have_count(2)
            expect(gallery.locator(".rps-campaign-card:visible .rps-campaign-progress-label").filter(has_text="£3.5 raised of £25")).to_be_visible()
            assert "Past Appeal" not in gallery.inner_text()
            expect(gallery.locator(".rps-campaign-card:visible").get_by_role("progressbar",name="Fundraising progress: Vet Appeal")).to_have_attribute("aria-valuenow","14")
            gauge = gallery.locator(".rps-campaign-card:visible .rps-campaign-thermometer-gauge").first.bounding_box()
            assert gauge["width"] > 5 * gauge["height"], gauge
        ids = page.locator("[data-rps-campaign-dialog]").evaluate_all("nodes => nodes.map(n => n.id)")
        assert len(ids) == len(set(ids)) == 6
        keys = page.locator("[data-payment-return-key^='gallery-']").evaluate_all("nodes => nodes.map(n => n.dataset.paymentReturnKey)")
        assert len(keys) == len(set(keys)) == 4, (keys, page.locator(".plugin-payments-widget").evaluate_all("nodes => nodes.map(n => [n.dataset.campaign, n.dataset.paymentReturnKey])"))
        columns = galleries.first.locator(".rps-campaign-grid").evaluate("(el) => getComputedStyle(el).gridTemplateColumns.split(' ').filter(x => x !== '0px').length")
        assert columns == (4 if width >= 1024 else 2), columns
        stable_height = galleries.nth(1).locator(".rps-campaign-grid").bounding_box()["height"]
        chosen = galleries.nth(1)
        closed = chosen.get_by_role("button", name="Closed", exact=True)
        if mobile: closed.tap()
        else: closed.press("Space")
        expect(closed).to_have_attribute("aria-pressed", "true")
        expect(chosen.locator(".rps-campaign-card:visible")).to_have_count(1)
        expect(galleries.first.locator(".rps-campaign-card:visible")).to_have_count(2)
        assert chosen.locator(".rps-campaign-grid").bounding_box()["height"] == stable_height
        past = chosen.locator('[data-rps-campaign-open][aria-label="View campaign: Past Appeal"]')
        if mobile: past.tap()
        else: past.press("Enter")
        archive_dialog = chosen.get_by_role("dialog", name="Past Appeal")
        expect(archive_dialog).to_be_visible()
        expect(archive_dialog.get_by_text("Care for former foster cats")).to_be_visible()
        expect(archive_dialog.get_by_text("This campaign is closed and is no longer accepting donations.")).to_be_visible()
        closed_progress = archive_dialog.get_by_role("progressbar")
        expect(closed_progress).to_have_attribute("aria-valuetext","£0 raised of £40")
        closed_box = closed_progress.bounding_box()
        assert closed_box["width"] > 5 * closed_box["height"], closed_box
        expect(archive_dialog.locator("[data-payment-continue]")).to_have_count(0)
        if mobile: archive_dialog.get_by_role("button",name="Close campaign").tap()
        else: page.keyboard.press("Escape")
        expect(past).to_be_focused()
        active = chosen.get_by_role("button", name="Active", exact=True)
        if mobile: active.tap()
        else: active.press("Space")

        button = chosen.locator('[data-rps-campaign-open][aria-label="View campaign: Vet Appeal"]')
        if mobile: button.tap()
        else: button.press("Enter")
        dialog = chosen.get_by_role("dialog",name="Vet Appeal")
        expect(dialog).to_be_visible()
        close = dialog.get_by_role("button",name="Close campaign")
        expect(close).to_be_focused()
        expect(dialog.get_by_role("progressbar")).to_have_attribute("aria-valuenow","14")
        if mobile: close.tap()
        else: page.keyboard.press("Escape")
        expect(dialog).not_to_be_visible()
        expect(button).to_be_focused()
        if mobile: button.tap()
        else: button.press("Enter")
        amount = dialog.locator('[data-payment-section="one_off"]:visible [data-payment-amount="5"]')
        submit = dialog.locator("[data-payment-continue]")
        if mobile: amount.tap(); submit.tap()
        else: amount.press("Enter"); submit.press("Enter")
        feedback = dialog.locator('[data-result-state="paid"]')
        expect(feedback).to_contain_text("No money was collected",timeout=45000)
        expect(dialog.get_by_role("progressbar")).to_have_attribute("aria-valuenow","14")
        expect(feedback).to_be_focused()
        expect(page.locator('dialog[open]')).to_have_count(1)
        expect(page.locator('[data-result-state]')).to_have_count(1)
        expect(page).not_to_have_url(re.compile("rps_donation_return="))
        assert 'utm_source=fixture' in page.url
        print(f"PASS {width}px: layout, keyboard/touch and exact second gallery modal return while same campaign is embedded separately")
        context.close()
    browser.close()
