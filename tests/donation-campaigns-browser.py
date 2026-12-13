"""Campaign settings, public shortcodes and Stripe checkout in a disposable WordPress."""
import os
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

site = os.environ["RPS_BASE"]
origin = urlsplit(site)
assert origin.hostname == "127.0.0.1" and origin.port
if os.environ.get("RPS_CAMPAIGN_TEST_ADMIN") != "fixtureadmin":
    raise RuntimeError("Disposable fixture login required.")
admin_page = site + "/wp-admin/admin.php?page=plugin-ui-suite&tab=payments&payments_section=campaigns"
public = site + "/?page_id=" + os.environ["RPS_TEST_PAGE"] + "&utm_source=fixture"

with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    def local(context):
        def route(request):
            dst = urlsplit(request.request.url)
            if dst.scheme != origin.scheme or dst.netloc != origin.netloc:
                return request.abort()
            return request.continue_()
        context.route("**/*", route)

    admin = browser.new_context(viewport={"width":1440,"height":900})
    local(admin)
    page = admin.new_page()
    page.goto(site + "/wp-login.php")
    page.locator("#user_login").fill("fixtureadmin")
    page.locator("#user_pass").fill("fixture-only-password")
    page.locator("#wp-submit").click()
    page.goto(admin_page)
    rows = page.locator("#ssp-campaigns .ssp-campaign")
    expect(rows).to_have_count(1)
    rows.first.locator("summary").click()
    def enter(row, field, value):
        row.locator(f'[name$="[{field}]"]').fill(value)
    enter(rows.first, "name", "Winter Appeal")
    enter(rows.first, "goal", "100")
    enter(rows.first, "one_off_presets", "5 | Food for a foster cat")
    page.get_by_role("button",name="Add another campaign").click()
    expect(rows).to_have_count(2)
    second = rows.nth(1)
    enter(second, "name", "Vet Appeal")
    enter(second, "goal", "25")
    enter(second, "one_off_presets", "5 | A first vet visit")
    rows.first.locator('[name$="[default_campaign]"]').check()
    second.locator('[name$="[default_campaign]"]').check()
    expect(rows.first.locator('[name$="[default_campaign]"]')).not_to_be_checked()
    expect(second.locator('[name$="[default_campaign]"]')).to_have_attribute("value","1")
    page.get_by_role("button",name="Add another campaign").click()
    retired = rows.nth(2)
    enter(retired, "name", "Past Appeal")
    retired.locator('[name$="[status]"]').select_option("archived")
    expect(retired.locator('[name$="[status]"]')).to_have_attribute("name","plugin_payments_settings_v1[campaigns][2][status]")
    page.locator('input[type="submit"][name="submit"]').click()
    expect(page.get_by_text("Payments settings saved.",exact=True)).to_be_visible(timeout=20000)
    expect(page.get_by_text('[donation_widget campaign="vet-appeal"]',exact=True)).to_be_visible()
    expect(page.get_by_text('[donation_widget campaign="winter-appeal"]',exact=True)).to_be_visible()
    expect(page.locator("#ssp-campaigns tr").filter(has_text="Sandbox totals").filter(has_text="£7")).to_have_count(1)
    page.goto(site + "/wp-admin/admin.php?page=plugin-ui-suite&tab=payments&payments_section=embed")
    expect(page.get_by_role("heading",name="Donation Widget Embed")).to_be_visible()
    expect(page.get_by_label("Single campaign shortcode")).to_have_value('[donation_widget campaign="vet-appeal"]')
    page.get_by_label("Choose a campaign").select_option(label="Winter Appeal")
    expect(page.get_by_label("Single campaign shortcode")).to_have_value('[donation_widget campaign="winter-appeal"]')
    expect(page.get_by_label("Campaign gallery shortcode")).to_have_value('[donation_campaign_gallery]')
    admin.close()
    print("PASS actual WordPress settings and Embed chooser: names, cloned rows, default and both shortcodes")

    guest = browser.new_context(viewport={"width":390,"height":850},has_touch=True,is_mobile=True,
                                extra_http_headers={"X-RPS-Return-Status":"paid","X-RPS-Campaign-Fixture":"vet-appeal"})
    local(guest)
    page = guest.new_page()
    assert page.goto(public).ok
    widgets = page.locator(".plugin-payments-widget")
    expect(widgets).to_have_count(2)
    expect(widgets.first).to_have_attribute("data-campaign","vet-appeal")
    expect(widgets.first.get_by_role("heading",name="Vet Appeal")).to_be_visible()
    expect(widgets.first.get_by_text("£3.5 raised of £25")).to_have_count(0)
    expect(widgets.nth(1)).to_have_attribute("data-campaign","winter-appeal")
    expect(widgets.nth(1).get_by_role("heading",name="Winter Appeal")).to_be_visible()
    expect(page.get_by_text("This campaign is not accepting donations.")).to_have_count(2)

    from email import policy
    from email.parser import BytesParser
    with page.expect_request(lambda request: request.method == "POST" and "admin-ajax.php" in request.url) as checkout:
        widgets.first.locator('[data-payment-amount="5"]:visible').tap()
        widgets.first.locator('[data-payment-continue]').tap()
    request = checkout.value
    header = f'Content-Type: {request.headers["content-type"]}\r\n\r\n'.encode()
    body = BytesParser(policy=policy.default).parsebytes(header + request.post_data_buffer)
    fields = {part.get_param("name",header="content-disposition"): part.get_payload(decode=True).decode() for part in body.iter_parts()}
    assert fields["campaign"] == "vet-appeal"
    expect(widgets.first.locator("[data-result-state]")).to_have_attribute("data-result-state","paid",timeout=15000)
    expect(widgets.nth(1).locator("[data-result-state]")).to_have_count(0)
    endpoint = site + "/wp-admin/admin-ajax.php"
    for slug in ("past-appeal","no-such-campaign"):
        response = guest.request.post(endpoint,form={"action":"plugin_payments_checkout","nonce":fields["nonce"],"amount":"5","campaign":slug})
        assert response.status == 400 and "not accepting donations" in response.json()["data"]["message"]
    print("PASS plain/default, explicit/archived/missing campaigns, correct Stripe metadata and return widget")
    browser.close()
