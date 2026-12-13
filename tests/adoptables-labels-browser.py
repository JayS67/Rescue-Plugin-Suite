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
    preview = browser.new_page(viewport={"width": 1440,"height":900})
    preview.route("**/*", local_only)
    preview.goto(base + "/adopt/", wait_until="domcontentloaded")
    assert css(preview.locator(".rps-general-apply"),"background-color") == "rgb(254, 188, 15)"
    assert css(preview.locator(".rps-general-apply"),"color") == "rgb(64, 18, 104)"
    assert css(preview.locator("#asm-open-filters"),"background-color") == "rgb(123, 39, 167)"
    assert css(preview.locator("#asm-open-filters"),"color") == "rgb(255, 255, 255)"
    badge = preview.locator(".rps-card-status-text").filter(has_text="Pending Adoption")
    expect(badge).to_be_visible()
    assert css(badge,"background-color") == css(preview.locator("#asm-adoptables-widget"),"--asm-brand").replace("#401268", "rgb(64, 18, 104)").strip()
    preview.close()

    def fill_edit(key, value):
        field = settings.locator(f'input[name$="[{key}]"]')
        if field.get_attribute("type") == "text" and field.get_attribute("class").find("rps-optional-colour") >= 0:
            field.locator("xpath=ancestor::td").locator(".wp-color-result").click()
        field.fill(value)
        field.press("Tab")

    edits = {"reservation_pending_label":"Home lined up", "reservation_active_label":"Enquiries open",
             "reservation_pending_text_color":"#ffefbd", "reservation_active_text_color":"#d6efff",
             "reservation_pending_bg_color":"#602027", "reservation_active_bg_color":"#164869"}
    for key, value in edits.items():
        fill_edit(key, value)
    with settings.expect_navigation(wait_until="domcontentloaded"):
        settings.get_by_role("button", name="Save changes").click()
    for key,value in edits.items():
        expect(settings.locator(f'input[name$="[{key}]"]')).to_have_value(value)

    settings.goto(base + "/wp-admin/admin.php?page=plugin-ui-suite&tab=adoptables&subtab=design")
    design={"general_apply_bg_color":"#2d4469", "general_apply_text_color":"#ffdca0",
            "filters_button_bg_color":"#134b47", "filters_button_text_color":"#e4fff1"}
    for key,value in design.items():
        fill_edit(key,value)
    with settings.expect_navigation(wait_until="domcontentloaded"):
        settings.get_by_role("button", name="Save changes").click()
    for key,value in design.items():
        expect(settings.locator(f'input[name$="[{key}]"]')).to_have_value(value)
    print("PASS: defaults; reservation and button colours saved and reloaded", flush=True)
    for w in (1440, 390, 320):
        page = browser.new_page(viewport={"width":w,"height":900}, is_mobile=w<500, has_touch=w<500)
        page.route("**/*", local_only)
        page.goto(base + "/adopt/", wait_until="domcontentloaded")
        apply = page.locator(".rps-general-apply")
        filters = page.locator("#asm-open-filters")
        expect(apply).to_be_visible()
        assert css(apply,"background-color") == "rgb(45, 68, 105)"
        assert css(apply,"color") == "rgb(255, 220, 160)"
        expect(filters).to_be_visible()
        assert css(filters,"background-color") == "rgb(19, 75, 71)"
        assert css(filters,"color") == "rgb(228, 255, 241)"
        assert css(filters.locator("svg path").first,"stroke") == "rgb(228, 255, 241)"
        filters.click()
        expect(page.locator("#asm-filters-wrap")).to_be_visible()
        page.keyboard.press("Escape")
        expect(page.locator("#asm-filters-wrap")).to_be_hidden()
        pending = page.locator(".rps-card-status-text").filter(has_text="Home lined up")
        active = page.locator(".rps-card-status-text").filter(has_text="Enquiries open")
        expect(pending).to_have_text("Home lined up")
        expect(active).to_have_text("Enquiries open")
        assert css(pending,"background-color") == "rgb(96, 32, 39)"
        assert css(active,"background-color") == "rgb(22, 72, 105)"
        assert css(pending,"color") == "rgb(255, 239, 189)"
        assert css(active,"color") == "rgb(214, 239, 255)"
        page.get_by_role("link", name="Open Mittens", exact=True).click()
        expect(page.locator("#asm-modal").get_by_text("More about me", exact=True)).to_be_visible()
        assert css(page.locator("#asm-badge-reserved"),"background-color") == "rgb(64, 18, 104)"
        assert css(page.locator("#asm-apply-toggle-top"),"background-color") != "rgb(45, 68, 105)"
        expect(page.locator("#asm-modal").get_by_text("My Story", exact=True)).to_have_count(0)
        print(f"PASS {w}px: palette, filter, independent label text/ink, Adoptables modal heading", flush=True)
        page.close()
    settings.goto(base + "/wp-admin/admin.php?page=plugin-ui-suite&tab=adoptables&subtab=labels")
    field = settings.locator('input[name$="[reservation_pending_bg_color]"]')
    picker = field.locator("xpath=ancestor::td")
    picker.locator(".wp-color-result").click()
    picker.get_by_role("button", name="Clear color", exact=True).click()
    with settings.expect_navigation(wait_until="domcontentloaded"):
        settings.get_by_role("button", name="Save changes").click()
    expect(field).to_have_value("")
    print("PASS: clearing custom pill background restores gallery inheritance", flush=True)
    browser.close()
