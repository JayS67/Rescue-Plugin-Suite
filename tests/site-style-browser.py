"""Run against a disposable WordPress seeded with site-style-seed.php."""
import os
from playwright.sync_api import sync_playwright

base = os.environ["RPS_BASE"]
general = base + "/wp-admin/admin.php?page=plugin-ui-suite&tab=global"
design = base + "/wp-admin/admin.php?page=plugin-ui-suite&tab=stats&subtab=design"
fixture = base + "/site-style-fixture/"


def field(page, section, name, type_=None):
    selector = f'input[name="suite[{section}][{name}]"]'
    return page.locator(selector + (f'[type={type_}]' if type_ else ':not([type=hidden])'))


def css(page, selector, prop):
    node = page.locator(selector).first
    return node.evaluate(f"el => getComputedStyle(el).{prop}")


def save(page, target):
    form = target.locator("xpath=ancestor::form")
    with page.expect_navigation(wait_until="domcontentloaded"):
        form.get_by_role("button", name="Save changes").click()


with sync_playwright() as playwright:
    browser = playwright.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    admin = browser.new_page()
    admin.set_default_timeout(9000)
    admin.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
    admin.goto(base + "/wp-login.php")
    admin.locator("#user_login").fill("fixtureadmin")
    admin.locator("#user_pass").fill("fixture-only-password")
    with admin.expect_navigation(wait_until="domcontentloaded"):
        admin.locator("#wp-submit").click()
    public = browser.new_page(viewport={"width": 1280, "height": 900})
    public.set_default_timeout(9000)
    public.route("**/*", lambda route: route.continue_() if route.request.url.startswith(base + "/") else route.abort())
    public.goto(fixture)
    title = ".plugin-stats-ui-wrap h2"
    feature = ".rps-featured-link"
    shop = ".ssshop .ssshop-cart-summary"
    caption = ".plugin-stats-ui-wrap .stat-caption"
    base_title = css(public, title, "fontSize")
    base_caption = css(public, caption, "fontSize")
    base_feature_radius = css(public, feature, "borderTopLeftRadius")
    base_shop_radius = css(public, shop, "borderTopLeftRadius")
    assert base_feature_radius != "7px" and base_shop_radius != "7px"
    admin.goto(general)
    radius = field(admin, "global", "widget_button_radius")
    radius.fill("7")
    for key, val in {
        "theme_title_font": "var(--fixture-heading)",
        "theme_title_size": "--fixture-title",
        "theme_small_size": "--fixture-caption",
        "theme_button_font": "--wp--preset--font-family--fixture",
        "theme_button_size": "--fixture-button-size",
        "theme_body_font": "--not-allowed);",
    }.items():
        field(admin, "global", key).fill(val)
    for role in ("title", "button"):
        field(admin, "global", "theme_type_" + role, "checkbox").check()
    save(admin, radius)
    assert radius.input_value() == "7"
    assert field(admin, "global", "theme_title_font").input_value() == "--fixture-heading"
    assert field(admin, "global", "theme_body_font").input_value() == ""
    public.reload()
    assert css(public, title, "fontFamily") == "monospace", (css(public, title, "fontFamily"), public.locator("body").evaluate("(el) => getComputedStyle(el).getPropertyValue('--fixture-heading')"), public.locator("head style").count())
    assert css(public, title, "fontSize") == "31px"
    assert css(public, caption, "fontSize") == base_caption
    assert css(public, feature, "fontFamily") == "serif"
    assert css(public, feature, "fontSize") == "18px"
    assert css(public, feature, "borderTopLeftRadius") == "7px"
    assert css(public, shop, "borderTopLeftRadius") == "7px"
    assert css(public, "#host-button", "borderTopLeftRadius") == "3px"
    public.set_viewport_size({"width": 390, "height": 844})
    assert css(public, title, "fontSize") == "25px"
    assert css(public, feature, "borderTopLeftRadius") == "7px"
    print("PASS desktop and mobile typography variables, separate switches and global button radius")
    for destination, control in [("/adopt/", ".rps-general-apply"), ("/shop-type-product/", ".ssshop-personalise")]:
        public.goto(base + destination)
        assert css(public, control, "borderTopLeftRadius") == "7px", (destination, control)
    public.goto(base + "/adopt/")
    assert css(public, "#asm-apply-toggle-top", "borderTopLeftRadius") == "7px"
    print("PASS Adoptables, body-appended animal modal and standalone Shop product receive global radius")

    admin.goto(design)
    hide_title = field(admin, "stats", "hide_title", "checkbox")
    for key in ("hide_title", "hide_subheading", "hide_footer"):
        field(admin, "stats", key, "checkbox").check()
    save(admin, hide_title)
    assert hide_title.is_checked()
    public.goto(fixture)
    stats = public.locator(".plugin-stats-ui-wrap")
    for selector in ("h2", ".rps-eyebrow", ".rps-widget-subtitle", ".rps-widget-footer"):
        assert stats.locator(selector).count() == 0, selector
    assert stats.get_by_role("combobox", name="Impact statistics year").is_visible()
    assert stats.locator("[data-plugin-grid]").is_visible()
    hide_title.uncheck()
    save(admin, hide_title)
    public.reload()
    assert stats.locator("h2").is_visible() and stats.locator(".rps-widget-subtitle").count() == 0
    print("PASS Impact quick checkboxes save, hide their parts, preserve controls and restore title independently")

    admin.goto(general)
    radius.fill("0")
    field(admin, "global", "theme_type_title", "checkbox").uncheck()
    save(admin, radius)
    public.set_viewport_size({"width": 1280, "height": 900})
    public.reload()
    assert css(public, feature, "borderTopLeftRadius") == "0px"
    assert css(public, title, "fontSize") == base_title
    radius.fill("")
    save(admin, radius)
    public.reload()
    assert css(public, feature, "borderTopLeftRadius") == base_feature_radius
    assert css(public, shop, "borderTopLeftRadius") == base_shop_radius
    print("PASS zero makes square corners; blank retains individual widget defaults")
