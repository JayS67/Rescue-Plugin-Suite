"""Visit public campaign URLs, verify discovery, and exercise direct-page Stripe return."""
import os
import re
from urllib.parse import urlsplit
from xml.etree import ElementTree

from playwright.sync_api import expect, sync_playwright

root = os.environ["RPS_BASE"]
local = urlsplit(root)
assert local.hostname == "127.0.0.1" and local.scheme == "http" and local.port
pretty = os.environ.get("RPS_CAMPAIGN_PRETTY") == "1"
prefix = "/donation-campaigns/" if pretty else "/?rps_donation_campaign="
suffix = "/" if pretty else ""
sitemap_path = "/rps-donation-campaigns-sitemap.xml" if pretty else "/?rps_donation_campaign_sitemap=1"
urls = {slug: root + prefix + slug + suffix for slug in ("vet-appeal","winter-appeal","past-appeal")}
campaign = urls["vet-appeal"]

with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    ctx = browser.new_context(viewport={"width":390,"height":850},has_touch=True,is_mobile=True,
        extra_http_headers={"X-RPS-Return-Status":"paid"})
    def restrict(route):
        site = urlsplit(route.request.url)
        return route.continue_() if (site.scheme,site.netloc)==(local.scheme,local.netloc) else route.abort()
    ctx.route("**/*", restrict)
    page = ctx.new_page()
    response = page.goto(campaign)
    assert response and response.ok, (response.status, page.url)
    expect(page).to_have_title(re.compile("Vet Appeal"))
    expect(page.get_by_role("heading",name="Vet Appeal",level=1)).to_be_visible()
    expect(page.locator('link[rel="canonical"]')).to_have_attribute("href",campaign)
    expect(page.locator('meta[property="og:url"]')).to_have_attribute("content",campaign)
    expect(page.locator('meta[name="robots"][content*="noindex"]')).to_have_count(0)
    expect(page.locator(".rps-campaign-thermometer")).to_have_count(1)
    expect(page.locator(".plugin-payments-widget")).to_have_attribute("data-campaign","vet-appeal")
    response = page.goto(urls["past-appeal"])
    assert response and response.ok
    expect(page.get_by_role("heading",name="Past Appeal",level=1)).to_be_visible()
    expect(page.get_by_text("This campaign is closed",exact=False)).to_be_visible()
    expect(page.locator(".plugin-payments-widget")).to_have_count(0)
    assert page.goto(root + prefix + "does-not-exist" + suffix).status == 404
    sitemap = ctx.request.get(root + sitemap_path)
    assert sitemap.ok
    locs = {el.text for el in ElementTree.fromstring(sitemap.text()).findall(".//{*}loc")}
    assert locs == set(urls.values()), locs
    if pretty:
        native = ctx.request.get(root + "/wp-sitemap-rpscampaigns-1.xml")
        if native.status == 501 and os.environ.get("RPS_FIXTURE_NO_SIMPLEXML") == "1":
            assert "SimpleXML" in native.text()
            print("NOTE WordPress native XML renderer lacks SimpleXML in this fixture; custom XML was verified above")
        else:
            assert native.ok, native.status
            assert {node.text for node in ElementTree.fromstring(native.text()).findall(".//{*}loc")} == locs
    print(f"PASS {'pretty' if pretty else 'plain'} permalinks: unique canonical URLs, campaign sitemap, active and closed pages, unknown 404")
    page.goto(campaign + ("?" if pretty else "&") + "utm_source=fixture")
    widget = page.locator(".plugin-payments-widget")
    widget.locator('[data-payment-amount="5"]:visible').tap()
    widget.locator('[data-payment-continue]').tap()
    expect(widget.locator('[data-result-state="paid"]')).to_be_visible(timeout=20000)
    expect(page).not_to_have_url(re.compile("rps_donation_return="))
    assert "utm_source=fixture" in page.url
    expect(page.locator('link[rel="canonical"]')).to_have_attribute("href",campaign)
    print("PASS direct campaign page returned to its own Stripe result widget")
    gallery = root + "/?page_id=" + os.environ["RPS_TEST_PAGE"]
    page.goto(gallery)
    link = page.get_by_role("link",name="Campaign page: Vet Appeal").first
    expect(link).to_have_attribute("href",campaign)
    link.tap()
    expect(page).to_have_url(campaign)
    expect(page.get_by_role("heading",name="Vet Appeal",level=1)).to_be_visible()
    print("PASS crawler-friendly gallery link opens the exact canonical campaign page")
    browser.close()
