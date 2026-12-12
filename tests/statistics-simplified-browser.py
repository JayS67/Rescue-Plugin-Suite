"""Disposable offline WordPress only: save and render the Impact presets in WebKit."""
import os
import re
from datetime import datetime
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"].rstrip("/")
origin = urlsplit(base)
assert origin.scheme == "http" and origin.hostname == "127.0.0.1" and origin.port
year = datetime.now().year
post = int(os.environ["RPS_TEST_PAGE"])
capture = os.environ.get("RPS_IMPACT_CAPTURE")
expect.set_options(timeout=15_000)


def offline(route):
    dest = urlsplit(route.request.url)
    if (dest.scheme, dest.netloc) != (origin.scheme, origin.netloc):
        return route.abort()
    params = parse_qs(dest.query)
    route_path = params.get("rest_route", [dest.path])[0]
    if route_path.endswith("/in-care-count"):
        return route.fulfill(json={"count": 15})
    if route_path.endswith("/report"):
        def row(y):
            return {"year": y, "cats_brought_in": 40 if y == year else 31, "cats_adopted": 54,
                    "cats_vaccinated": 58, "cats_neutered": 22, "cats_chipped": 32}
        selected = params.get("year")
        return route.fulfill(json=[row(int(selected[0]))] if selected else [row(year), row(year - 1)])
    return route.continue_()


with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    admin_cx = browser.new_context()
    admin_cx.route("**/*", offline)
    admin = admin_cx.new_page()
    admin.goto(base + "/wp-login.php")
    admin.locator("#user_login").fill("fixtureadmin")
    admin.locator("#user_pass").fill("fixture-only-password")
    admin.locator("#wp-submit").click()
    admin.wait_for_url("**/wp-admin/**")

    def save(sub, changes):
        admin.goto(base + "/wp-admin/admin.php?page=plugin-ui-suite&tab=stats&subtab=" + sub, wait_until="domcontentloaded")
        fields = []
        for key, value in changes.items():
            field = admin.locator(f'[name="suite[stats][{key}]"]:not([type=hidden])')
            fields.append((field, value))
            if isinstance(value, bool):
                field.set_checked(value)
            elif key == "layout_preset":
                field.select_option(value)
            else:
                field.fill(value)
        form = admin.locator("form").filter(has=fields[0][0])
        form.locator("input[type=submit]").click()
        admin.wait_for_url(re.compile(r"[?&]updated=true(?:&|$)"), wait_until="domcontentloaded")
        for field, value in fields:
            if isinstance(value, bool):
                assert field.is_checked() == value
            else:
                expect(field).to_have_value(value)

    save("text", {"min_year": str(year - 1), "title_text": "Every number represents a life."})
    appearance = {"icon_background_color": "#633386", "icon_color": "#ffd86d",
                  "simplified_background_color": "#efe0f2", "simplified_text_color": "#2c1935",
                  "simplified_line_color": "#713a92", "simplified_display_color": "#401268"}

    for layout in os.environ.get("RPS_TEST_LAYOUTS", "tiles compact band simplified_1 simplified_2").split():
        save("design", {"layout_preset": layout, "transparent_background": False, **appearance})
        for width in (1440, 390):
            if layout in ("compact", "band") and width == 390:
                continue
            with browser.new_context(viewport={"width": width, "height": 900},
                                     is_mobile=width < 500, has_touch=width < 500,
                                     reduced_motion="reduce") as cx:
                cx.route("**/*", offline)
                page = cx.new_page()
                errors = []
                page.on("pageerror", lambda err: errors.append(str(err)))
                assert page.goto(base + "/?page_id=" + str(post)).ok
                widget = page.locator(".plugin-stats-ui-wrap")
                if width == 1440:
                    # Give the widget the same width a full-width Divi embed can use.
                    widget.evaluate("(el) => { el.style.width = '1120px'; el.style.maxWidth = 'none' }")
                expect(widget).to_have_attribute("data-rps-layout", layout)
                expect(widget.locator('[id$="_count_brought"]')).to_have_text("40")
                expect(widget.locator('[id$="_count_in_care"]')).to_have_text("15")
                expect(widget.locator(".counter-card:visible")).to_have_count(6)
                assert widget.evaluate("el => el.scrollWidth <= el.clientWidth + 1")
                if layout.startswith("simplified_"):
                    expect(widget.locator(".icon-float,.stat-caption,.paw-bg")).to_have_count(0)
                    expect(widget.locator(".rps-widget-backdrop")).to_have_css("background-color", "rgb(239, 224, 242)")
                    expect(widget.locator(".stat-heading").first).to_have_css("color", "rgb(44, 25, 53)")
                    expect(widget.locator("h2")).to_have_text("Every number represents a life.")
                    expect(widget.locator("h2")).to_have_css("color", "rgb(64, 18, 104)")
                    expect(widget.locator(".stat-number").first).to_have_css("color", "rgb(64, 18, 104)")
                    actual = widget.evaluate(r"""el => {
                        const card = el.querySelector('.counter-card');
                        const line = getComputedStyle(card, '::before');
                        const tracks = getComputedStyle(el.querySelector('[data-plugin-grid]')).gridTemplateColumns.trim().split(/\s+/);
                        return {line: line.backgroundColor, w:line.width, h:line.height, tracks: tracks.length, shadow: getComputedStyle(card).boxShadow};
                    }""")
                    assert actual["line"] == "rgb(113, 58, 146)" and actual["shadow"] == "none", actual
                    assert actual["h" if layout == "simplified_1" else "w"] == "3px", actual
                    assert actual["tracks"] == (6 if width == 1440 else 2), actual
                    expect(widget).to_have_css("border-bottom-width", "0px")
                    if width == 1440:
                        microchip = widget.locator('[id$="_card_chipped"] .stat-heading')
                        assert microchip.evaluate("el => el.getBoundingClientRect().height <= parseFloat(getComputedStyle(el).lineHeight) + 1")
                    select = widget.get_by_role("combobox", name="Impact statistics year")
                    assert select.bounding_box()["width"] < 160
                    select.focus()
                    expect(select).to_be_focused()
                    if capture and width == 1440:
                        select.blur()
                        page.evaluate("window.scrollTo(0, 0)")
                        widget.screenshot(path=str(Path(capture) / (layout + ".png")))
                    select.select_option(str(year - 1))
                    expect(widget.locator('[id$="_count_brought"]')).to_have_text("31")
                    expect(widget.locator('[id$="_card_in_care"]')).to_be_hidden()
                else:
                    expect(widget.locator(".icon-float").first).to_have_css("background-color", "rgb(99, 51, 134)")
                    expect(widget.locator(".icon-float svg").first).to_have_css("color", "rgb(255, 216, 109)")
                    assert widget.locator(".stat-caption").count() == 6
                assert not errors, errors
                print(f"PASS: saved {layout}, rendered at {width}px in WebKit.", flush=True)

    save("design", {"layout_preset": "simplified_2", "transparent_background": True})
    assert admin.goto(base + "/?page_id=" + str(post)).ok
    expect(admin.locator(".plugin-stats-ui-wrap .rps-widget-backdrop")).to_have_css("background-color", "rgba(0, 0, 0, 0)")
    browser.close()
