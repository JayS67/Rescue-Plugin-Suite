"""Disposable WordPress/WebKit acceptance test for Adoptables toolbar and labels."""
import os
from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]

def css(locator, prop):
    return locator.evaluate("(element, prop) => getComputedStyle(element).getPropertyValue(prop)", prop)

def local_only(route):
    if route.request.url.startswith(base + "/"):
        route.continue_()
    else:
        route.abort()

with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    settings = browser.new_page()
    settings.route("**/*", local_only)
    settings.goto(base + "/wp-login.php")
    settings.locator("#user_login").fill("fixtureadmin")
    settings.locator("#user_pass").fill("fixture-only-password")
    with settings.expect_navigation(wait_until="domcontentloaded"):
        settings.locator("#wp-submit").click()
    settings.goto(base + "/wp-admin/admin.php?page=plugin-ui-suite&tab=adoptables&subtab=labels")
    if "plugin-ui-suite-setup" in settings.url:
        settings.goto(base + "/wp-admin/admin.php?page=plugin-ui-suite&tab=adoptables&subtab=labels")
    edits = {"reservation_pending_label":"Home lined up", "reservation_active_label":"Enquiries open",
             "reservation_pending_text_color":"#ffefbd", "reservation_active_text_color":"#d6efff"}
    for key, value in edits.items():
        settings.locator(f'input[name$="[{key}]"]').fill(value)
    with settings.expect_navigation(wait_until="domcontentloaded"):
        settings.get_by_role("button", name="Save changes").click()
    for key,value in edits.items():
        expect(settings.locator(f'input[name$="[{key}]"]')).to_have_value(value)

    print("PASS: admin label texts and colours saved and reloaded", flush=True)
    for w in (1440, 390, 320):
        page = browser.new_page(viewport={"width":w,"height":900}, is_mobile=w<500, has_touch=w<500)
        page.route("**/*", local_only)
        page.goto(base + "/adopt/", wait_until="domcontentloaded")
        apply = page.locator(".rps-general-apply")
        filters = page.locator("#asm-open-filters")
        expect(apply).to_be_visible()
        assert css(apply,"background-color") == "rgb(254, 188, 15)"
        assert css(apply,"color") == "rgb(64, 18, 104)"
        expect(filters).to_be_visible()
        assert css(filters,"background-color") == "rgb(123, 39, 167)"
        assert css(filters,"color") == "rgb(255, 255, 255)"
        assert css(filters.locator("svg path").first,"stroke") == "rgb(255, 255, 255)"
        filters.click()
        expect(page.locator("#asm-filters-wrap")).to_be_visible()
        page.keyboard.press("Escape")
        expect(page.locator("#asm-filters-wrap")).to_be_hidden()
        pending = page.locator(".rps-card-status-text").filter(has_text="Home lined up")
        active = page.locator(".rps-card-status-text").filter(has_text="Enquiries open")
        expect(pending).to_have_text("Home lined up")
        expect(active).to_have_text("Enquiries open")
        assert css(pending,"color") == "rgb(255, 239, 189)"
        assert css(active,"color") == "rgb(214, 239, 255)"
        page.get_by_role("link", name="Open Mittens", exact=True).click()
        expect(page.locator("#asm-modal").get_by_text("More about me", exact=True)).to_be_visible()
        expect(page.locator("#asm-modal").get_by_text("My Story", exact=True)).to_have_count(0)
        print(f"PASS {w}px: palette, filter, independent label text/ink, Adoptables modal heading", flush=True)
        page.close()
    browser.close()
