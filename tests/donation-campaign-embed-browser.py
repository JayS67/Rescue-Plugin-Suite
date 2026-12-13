"""Individual campaign shortcode: title setting, photo fallback and isolated controls."""
import os
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]
site = urlsplit(base)
assert site.scheme == "http" and site.hostname == "127.0.0.1" and site.port
hide_title = os.environ.get("RPS_EMBED_HIDDEN") == "1"
url = base + "/?page_id=" + str(int(os.environ["RPS_EMBED_PAGE"]))

with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    for width in ((1440, 390) if not hide_title else (390, 320)):
        context = browser.new_context(viewport={"width":width,"height":850}, has_touch=width < 500)

        def route(request):
            target = urlsplit(request.request.url)
            if (target.scheme, target.netloc) != (site.scheme, site.netloc):
                return request.abort()
            if target.path.startswith("/fixture-photo-"):
                return request.fulfill(body=f'<svg xmlns="http://www.w3.org/2000/svg" width="200" height="100"><title>{target.path}</title><rect width="200" height="100" fill="#401268"/></svg>', content_type="image/svg+xml")
            return request.continue_()

        context.route("**/*", route)
        page = context.new_page()
        assert page.goto(url).ok
        explicit = page.locator(".rps-campaign-embed")
        expect(explicit).to_have_count(3)
        first, single, none = [explicit.nth(i) for i in range(3)]
        expect(first).to_have_accessible_name("Vet appeal public title")
        expect(first.get_by_role("heading", name="Vet appeal public title")).to_have_count(0 if hide_title else 1)
        if not hide_title:
            expect(first.get_by_role("heading", name="Vet appeal public title")).to_be_visible()
        expect(first.get_by_text("Long campaign description should not appear")).to_have_count(0)
        main = first.locator("[data-rps-campaign-main-photo]")
        expect(main).to_have_attribute("src", f"{base}/fixture-photo-one.svg")
        assert main.evaluate("img=>img.complete && img.naturalWidth > 0")
        selections = first.get_by_role("group", name="Campaign photos").get_by_role("button")
        expect(selections).to_have_count(2)
        assert selections.nth(1).bounding_box()["width"] >= 44
        if width < 500:
            selections.nth(1).tap()
        else:
            selections.nth(1).press("Enter")
        expect(main).to_have_attribute("src", f"{base}/fixture-photo-two.svg")
        expect(main).to_have_attribute("alt", "Vet appeal public title photo 2")
        expect(selections.nth(0)).to_have_attribute("aria-current", "false")
        expect(selections.nth(1)).to_have_attribute("aria-current", "true")
        expect(single.locator("[data-rps-campaign-main-photo]")).to_have_attribute("src", f"{base}/fixture-photo-cover.svg")
        expect(single.get_by_role("group", name="Campaign photos")).to_have_count(0)
        expect(none.locator("[data-rps-campaign-main-photo]")).to_have_count(0)
        expect(first.get_by_role("tab", name="Weekly")).to_be_visible()
        first.get_by_role("tab", name="Weekly").click()
        first.locator("[data-payment-section]:visible [data-payment-amount='5']").click()
        expect(first.get_by_role("button", name="Continue")).to_be_enabled()
        expect(first.locator("[data-payment-total]")).to_have_text("Total: £5.00 per week")
        expect(first).to_have_attribute("data-campaign","vet-appeal")
        expect(page.locator(".plugin-payments-widget:not(.rps-campaign-embed) [data-rps-campaign-embed-media]")).to_have_count(0)
        expect(page.get_by_text("This campaign is not accepting donations.")).to_be_visible()
        if os.environ.get("RPS_GALLERY_PAGE"):
            assert page.goto(f'{base}/?page_id={int(os.environ["RPS_GALLERY_PAGE"])}').ok
            page.get_by_role("link", name="View campaign: Vet appeal public title").click()
            dialog = page.get_by_role("dialog", name="Vet appeal public title")
            expect(dialog).to_be_visible()
            dialog.get_by_role("button", name="Show photo 2").click()
            expect(dialog.locator("[data-rps-campaign-main-photo]")).to_have_attribute("src", f"{base}/fixture-photo-two.svg")
            expect(dialog.get_by_role("button", name="Copy link to this campaign")).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
        print(f"PASS {width}px: title {'hidden' if hide_title else 'visible despite generic hidden title'}, campaign photos and weekly controls, featured-image fallback and closed/ordinary embeds.",flush=True)
        context.close()
    browser.close()
