"""Open campaign modals on an existing gallery page; never render a duplicate page."""
import os
import re
from urllib.parse import urlencode, urlsplit
from xml.etree import ElementTree

from playwright.sync_api import expect, sync_playwright

root = os.environ["RPS_BASE"]
site = urlsplit(root)
assert site.hostname == "127.0.0.1" and site.scheme == "http" and site.port
pretty = os.environ.get("RPS_CAMPAIGN_PRETTY") == "1"
gallery_url = root + ("/donate/" if pretty else "/?page_id=" + os.environ["RPS_TEST_PAGE"])

def share(slug, sequence=None, tracking=False):
    params = {} if pretty else {"rps_donation_campaign":slug}
    if sequence is not None:
        params["rps_campaign_gallery"] = str(sequence)
    if tracking:
        params["utm_source"] = "fixture"
    if pretty:
        return gallery_url + slug + "/" + (("?" + urlencode(params)) if params else "")
    return gallery_url + "&" + urlencode(params)

with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    ctx = browser.new_context(viewport={"width":390,"height":850},has_touch=True,is_mobile=True,
        extra_http_headers={"X-RPS-Return-Status":"paid"})
    def restrict(route):
        dst = urlsplit(route.request.url)
        return route.continue_() if (dst.scheme,dst.netloc)==(site.scheme,site.netloc) else route.abort()
    ctx.route("**/*", restrict)
    page = ctx.new_page()
    assert page.goto(gallery_url).ok
    expect(page.get_by_role("heading",name="Donation campaigns")).to_have_count(2)
    expect(page.locator("dialog[open]")).to_have_count(0)
    link = page.get_by_role("link",name="View campaign: Vet Appeal")
    expect(link.first).to_have_attribute("href",share("vet-appeal"))
    expect(link.nth(1)).to_have_attribute("href",share("vet-appeal",2))
    galleries = page.locator(".rps-campaign-gallery")
    second = galleries.nth(1)
    expect(second.locator(".rps-card-footer").first).to_have_css("justify-content", "center")
    expect(second.locator(".rps-campaign-filter")).to_have_css("justify-content", "end")
    card = second.locator(".rps-campaign-card").first
    card.scroll_into_view_if_needed()
    # A tap on the body (not on the footer) follows the same accessible link.
    card.locator(".rps-card-media").tap(position={"x": 20, "y": 20}, force=True)
    expect(page).to_have_url(share("vet-appeal",2))
    expect(page.locator(".rps-campaign-gallery").nth(1).get_by_role("dialog",name="Vet Appeal")).to_be_visible()
    assert page.reload().ok  # A shared URL must also work on an independent navigation.
    expect(page).to_have_title(re.compile("Vet Appeal"))
    expect(page.locator('link[rel="canonical"]')).to_have_attribute("href",share("vet-appeal"))
    expect(page.locator('meta[property="og:url"]')).to_have_attribute("content",share("vet-appeal"))
    expect(page.locator(".rps-campaign-page")).to_have_count(0)
    galleries = page.locator(".rps-campaign-gallery")
    named = galleries.nth(1).get_by_role("dialog",name="Vet Appeal")
    expect(named).to_be_visible()
    expect(galleries.first.locator("dialog[open]")).to_have_count(0)
    expect(page.locator('dialog[open]')).to_have_count(1)

    named.get_by_role("button", name="Close campaign").tap()
    expect(page).to_have_url(gallery_url)
    expect(link.nth(1)).to_be_focused()
    if pretty:
        legacy_query = gallery_url + "?rps_donation_campaign=vet-appeal&utm_source=fixture"
        assert page.goto(legacy_query).ok
        expect(page.get_by_role("dialog",name="Vet Appeal")).to_be_visible()
        expect(page.locator('link[rel="canonical"]')).to_have_attribute("href",share("vet-appeal"))
        assert ctx.request.get(gallery_url + "not-a-campaign/").status == 404

    assert page.goto(share("past-appeal")).ok
    closed = page.get_by_role("dialog",name="Past Appeal")
    expect(closed).to_be_visible()
    expect(closed.locator(".plugin-payments-widget")).to_have_count(0)
    expect(galleries.first.get_by_role("button",name="Closed",exact=True)).to_have_attribute("aria-pressed","true")
    old = root + ("/donation-campaigns/vet-appeal/" if pretty else "/?rps_donation_campaign=vet-appeal")
    redirect = ctx.request.get(old,max_redirects=0)
    assert redirect.status == 302 and redirect.headers["location"] == share("vet-appeal"), redirect.headers
    assert page.goto(old).ok
    expect(page).to_have_url(share("vet-appeal"))
    expect(page.get_by_role("dialog",name="Vet Appeal")).to_be_visible()
    sitemap_url = root + ("/rps-donation-campaigns-sitemap.xml" if pretty else "/?rps_donation_campaign_sitemap=1")
    sitemap = ctx.request.get(sitemap_url)
    assert sitemap.ok
    expected = {share(slug) for slug in ("vet-appeal","winter-appeal","past-appeal")}
    assert {node.text for node in ElementTree.fromstring(sitemap.text()).findall(".//{*}loc")} == expected
    if pretty and os.environ.get("RPS_ALTERNATE_GALLERY_PAGE"):
        alternate = root + "/gallery-examples/"
        alternate_campaign = alternate + "vet-appeal/"
        assert page.goto(alternate).ok
        expect(page.get_by_role("link",name="View campaign: Vet Appeal")).to_have_attribute("href",alternate_campaign)
        assert page.goto(alternate_campaign).ok
        expect(page.get_by_role("dialog",name="Vet Appeal")).to_be_visible()
        expect(page.locator('link[rel="canonical"]')).to_have_attribute("href",alternate_campaign)
        expect(page.get_by_role("button",name="Close campaign")).to_be_visible()
        page.keyboard.press("Escape")
        expect(page).to_have_url(alternate)
        existing = alternate + "winter-appeal/"
        assert page.goto(existing).ok
        expect(page.get_by_text("This ordinary child page must remain intact.")).to_be_visible()
        expect(page.locator("dialog[open]")).to_have_count(0)
        assert page.goto(alternate).ok
        collision_fallback = alternate + "?rps_donation_campaign=winter-appeal"
        expect(page.get_by_role("link",name="View campaign: Winter Appeal")).to_have_attribute("href",collision_fallback)
        assert page.goto(collision_fallback).ok
        expect(page.get_by_role("dialog",name="Winter Appeal")).to_be_visible()
        print("PASS second gallery host keeps its own permalink; existing WordPress child page stays intact.")
    print(f"PASS {'pretty' if pretty else 'plain'} gallery modal links: exact instance, permalink redirect, closed history and sitemap without a standalone page")

    assert page.goto(share("vet-appeal",2,tracking=True)).ok
    expect(named).to_be_visible()
    named.locator('[data-payment-amount="5"]:visible').tap()
    named.locator('[data-payment-continue]').tap()
    expect(named.locator('[data-result-state="paid"]')).to_be_visible(timeout=20000)
    expect(page.locator('dialog[open]')).to_have_count(1)
    expect(page).to_have_url(share("vet-appeal",2,tracking=True))
    print("PASS verified Stripe return retains the shareable gallery URL and the exact modal")
    browser.close()
