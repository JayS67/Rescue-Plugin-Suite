"""Verify admin photo ordering and persistence in the seeded disposable fixture."""
import os
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]
parts = urlsplit(base)
assert parts.scheme == "http" and parts.hostname == "127.0.0.1" and parts.port
assert os.environ["RPS_CAMPAIGN_TEST_ADMIN"] == "fixtureadmin"
urls = [base + "/campaign-visual-fixture.svg", base + "/campaign-visual-fixture-2.svg"]
admin_url = base + "/wp-admin/admin.php?page=plugin-ui-suite&tab=payments&payments_section=campaigns"

def restrict(route):
    target = urlsplit(route.request.url)
    return route.continue_() if (target.scheme, target.netloc) == (parts.scheme, parts.netloc) else route.abort()

with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    page = browser.new_page()
    page.route("**/*",restrict)
    page.goto(base + "/wp-login.php")
    page.locator("#user_login").fill("fixtureadmin")
    page.locator("#user_pass").fill("fixture-only-password")
    page.locator("#wp-submit").click()
    page.goto(admin_url)
    row = page.locator("#ssp-campaigns .ssp-campaign").filter(has=page.locator('[name$="[slug]"][value="vet-appeal"]'))
    if not row.evaluate("node => node.open"): row.locator("summary").click()
    order = row.locator("[data-rps-campaign-photo-order]")
    expect(order.locator("li")).to_have_count(2)
    row.get_by_role("button",name="Choose photos from media library").click()
    media = page.locator(".media-frame:visible")
    expect(media).to_be_visible()
    page.locator(".media-modal-close:visible").click()
    expect(media).to_be_hidden()
    order.get_by_role("button",name="Move up: " + urls[1],exact=True).click()
    expect(order.locator("li").first).to_contain_text(urls[1])
    page.locator('input[type="submit"][name="submit"]').click()
    expect(page.get_by_text("Payments settings saved.",exact=True)).to_be_visible()
    if not row.evaluate("node => node.open"): row.locator("summary").click()
    expect(order.locator("li").first).to_contain_text(urls[1])
    expect(row.locator('[name$="[featured_image]"]')).to_have_value(urls[0])
    page.goto(base + "/?page_id=" + os.environ["RPS_CAMPAIGN_VISUAL_PAGE"])
    button = page.locator('[data-rps-campaign-open][aria-label="View campaign: Vet Appeal"]').first
    button.press("Enter")
    modal = page.get_by_role("dialog",name="Vet Appeal")
    expect(modal).to_be_visible()
    expect(modal.locator("[data-rps-campaign-main-photo]")).to_have_attribute("src",urls[1])
    expect(page.locator(".rps-campaign-card:visible").first.locator(".rps-card-media img")).to_have_attribute("src",urls[0])
    page.goto(admin_url)
    if not row.evaluate("node => node.open"): row.locator("summary").click()
    order.get_by_role("button",name="Move up: " + urls[0],exact=True).click()
    page.locator('input[type="submit"][name="submit"]').click()
    expect(page.get_by_text("Payments settings saved.",exact=True)).to_be_visible()
    print("PASS: WordPress Media Library picker opens, ordered photos save and display in that order; featured card image unchanged.")
    browser.close()
