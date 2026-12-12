"""Exercise the WordPress Filters form and Featured gallery in a disposable fixture."""
import base64
import os
from playwright.sync_api import expect, sync_playwright

origin = os.environ["RPS_BASE"]

def handle(route):
    url = route.request.url
    if not url.startswith(origin + "/"):
        route.abort()
    elif "/animal-image?" in url:
        route.fulfill(content_type="image/gif", body=base64.b64decode("R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7"))
    else:
        route.continue_()

with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    admin = browser.new_page()
    admin.route("**/*", handle)
    admin.goto(origin + "/wp-login.php")
    admin.locator("#user_login").fill("fixtureadmin")
    admin.locator("#user_pass").fill("fixture-only-password")
    with admin.expect_navigation(wait_until="domcontentloaded"):
        admin.locator("#wp-submit").click()
    url = origin + "/wp-admin/admin.php?page=plugin-ui-suite&tab=featured&subtab=filters"
    admin.goto(url, wait_until="domcontentloaded")
    mode = admin.locator('select[name="suite[featured][mode]"]')
    expect(mode).to_have_value("manual")
    expect(mode.locator('option[value="longest"]')).to_have_text("Longest residents")
    mode.select_option("longest")
    admin.locator('input[name="suite[featured][count]"]').fill("2")
    with admin.expect_navigation(wait_until="domcontentloaded"):
        mode.locator("xpath=ancestor::form").get_by_role("button", name="Save changes").click()
    admin.goto(url, wait_until="domcontentloaded")
    expect(mode).to_have_value("longest")
    for width in (1440, 390):
        page = browser.new_page(viewport={"width": width, "height": 900})
        page.route("**/*", handle)
        response = page.goto(origin + "/featured/", wait_until="domcontentloaded")
        assert response.ok
        names = page.locator(".rps-featured-card .rps-featured-name")
        expect(names).to_have_text(["Longest fictional cat", "Second fictional cat"])
        rps_link = page.locator(".rps-featured-link").first.get_attribute("href")
        assert rps_link and "92" in rps_link
        page.close()
    print("PASS Filters saves Longest residents; desktop and phone show the measured longest available cats in order.")
