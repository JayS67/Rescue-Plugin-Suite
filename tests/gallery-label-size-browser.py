"""Run with the disposable rps-ci-seed.php site and gallery-label-size-mu.php."""
import base64
import os
from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]
pixel = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAFElEQVR4nGNMdelgwAaYsIoOWgkA8ssBQf52+lMAAAAASUVORK5CYII=")
widgets = (
    ("adoptables", "/adopt/", "Mittens", "#asm-modal", 19),
    ("adopted", "/happy-tails/", "Daisy", "#asm-plugin-modal", 16),
)


def offline(route):
    url = route.request.url
    if not url.startswith(base + "/"):
        route.abort()
    elif "/animal-image?" in url:
        route.fulfill(body=pixel, content_type="image/png")
    else:
        route.continue_()


def css(locator, property_name):
    return locator.evaluate("(node, propertyName) => getComputedStyle(node).getPropertyValue(propertyName)", property_name)


def save(page, field, value):
    field.fill(value)
    with page.expect_navigation(wait_until="domcontentloaded"):
        field.locator("xpath=ancestor::form").get_by_role("button", name="Save changes").click()
    expect(field).to_have_value(value)


with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    admin = browser.new_page()
    admin.route("**/*", offline)
    admin.goto(base + "/wp-login.php")
    admin.locator("#user_login").fill("fixtureadmin")
    admin.locator("#user_pass").fill("fixture-only-password")
    with admin.expect_navigation(wait_until="domcontentloaded"):
        admin.locator("#wp-submit").click()
    defaults = {}
    for module, path, _, _, _ in widgets:
        default = browser.new_page(viewport={"width": 1280, "height": 900})
        default.route("**/*", offline)
        default.goto(base + path)
        breed = default.locator(".rps-card-breed").first
        expect(breed).to_have_text("Domestic shorthair")
        defaults[module] = css(breed, "font-size")
        default.close()
    admin.goto(base + "/wp-admin/admin.php?page=plugin-ui-suite&tab=global")
    save(admin, admin.get_by_role("spinbutton", name="Global button corner radius (px)"), "48")
    for module, path, cat_name, modal_id, size in widgets:
        admin.goto(base + f"/wp-admin/admin.php?page=plugin-ui-suite&tab={module}&subtab=design")
        size_field = admin.get_by_role("spinbutton", name="Card label size (px)")
        expect(size_field).to_have_value("")
        save(admin, size_field, str(size))
        for width in (1280, 390, 320):
            page = browser.new_page(viewport={"width": width, "height": 900}, is_mobile=width < 500, has_touch=width < 500)
            page.route("**/*", offline)
            page.goto(base + path)
            breed = page.locator(".rps-card-breed").first
            expect(breed).to_have_text("Domestic shorthair")
            assert css(breed, "font-size") == f"{size}px"
            if module == "adoptables":
                badge = page.locator(".rps-card-status-text").first
                expect(badge).to_have_text("Pending Adoption")
                assert css(badge, "font-size") == f"{size}px"
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
            card = page.get_by_role("link", name=f"Open {cat_name}", exact=True) if module == "adoptables" else page.get_by_role("link", name=f"View adoption story for {cat_name}", exact=True)
            card.press("Enter") if width >= 500 else card.tap()
            modal = page.locator(modal_id)
            expect(modal).to_be_visible()
            thumbs = modal.get_by_role("button", name=f"Show {cat_name} photo ", exact=False)
            expect(thumbs).to_have_count(3)
            expect(thumbs.nth(0)).to_have_attribute("aria-current", "true")
            for thumb in thumbs.all():
                bounds = thumb.bounding_box()
                assert bounds and abs(bounds["width"] - bounds["height"]) <= 1, bounds
                assert css(thumb, "border-top-left-radius") == "12px"
            close = modal.get_by_role("button", name="Close", exact=True)
            assert css(close, "border-top-left-radius") == "48px"
            thumbs.nth(1).press("Enter") if width >= 500 else thumbs.nth(1).tap()
            expect(thumbs.nth(1)).to_have_attribute("aria-current", "true")
            close.click()
            expect(modal).to_be_hidden()
            page.close()
        save(admin, size_field, "")
        check = browser.new_page(viewport={"width": 1280, "height": 900})
        check.route("**/*", offline)
        check.goto(base + path)
        breed = check.locator(".rps-card-breed").first
        expect(breed).to_have_text("Domestic shorthair")
        assert css(breed, "font-size") == defaults[module]
        check.close()
        print(f"PASS: {module} per-widget label size, reset and square keyboard/touch photo selectors at 1280, 390 and 320 px", flush=True)
    browser.close()
