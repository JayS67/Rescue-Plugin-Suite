"""Verify four stable slots, pagination and deep links in loopback WordPress."""
import os
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]
assert urlsplit(base).hostname == "127.0.0.1"
page_url = base + "/?page_id=" + os.environ["RPS_CAMPAIGN_VISUAL_PAGE"]

with sync_playwright() as p:
    browser = p.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    for width in (1440, 820, 390, 320):
        context = browser.new_context(viewport={"width":width, "height":850}, has_touch=width<500)
        context.route("**/*", lambda route: route.continue_() if urlsplit(route.request.url).netloc == urlsplit(base).netloc else route.abort())
        page = context.new_page()
        assert page.goto(page_url).ok
        gallery = page.locator(".rps-campaign-gallery")
        expect(gallery.locator(".rps-campaign-paws svg").first).to_be_visible()
        paws = gallery.locator(".rps-campaign-paws svg")
        assert paws.count() >= 2
        expect(gallery.locator(".rps-campaign-paws")).to_have_attribute("aria-hidden", "true")
        assert paws.first.evaluate("""paw => {
            const animation = paw.getAnimations()[0];
            if (!animation || animation.animationName !== 'rps-campaign-paw') return false;
            const { duration, delay } = animation.effect.getTiming();
            animation.pause();
            animation.currentTime = delay + duration * 0.5;
            const peak = { opacity: +getComputedStyle(paw).opacity, transform: getComputedStyle(paw).transform };
            animation.currentTime = delay + duration * 0.9;
            const end = getComputedStyle(paw);
            return duration >= 3600 && duration <= 5200 && peak.opacity > +end.opacity
                && end.transform !== peak.transform && end.pointerEvents === 'none';
        }""")
        assert paws.nth(1).evaluate("paw=>paw.getAnimations()[0].effect.getTiming().delay") < 0
        page.emulate_media(reduced_motion="reduce")
        assert paws.evaluate_all("""elements => elements.every(paw =>
            paw.getAnimations().length === 0 && +getComputedStyle(paw).opacity > 0)""")
        page.emulate_media(reduced_motion="no-preference")
        expect(gallery.locator(".rps-campaign-filter")).to_have_attribute("data-rps-campaign-filter-container","false")
        assert gallery.locator(".rps-campaign-filter").evaluate("e=>getComputedStyle(e).backgroundColor") == "rgba(0, 0, 0, 0)"
        grid = gallery.locator(".rps-campaign-grid")
        heights = lambda: (grid.bounding_box()["height"], gallery.bounding_box()["height"])
        initial = heights()
        shown = grid.locator(".rps-campaign-card:visible")
        expect(shown).to_have_count(4)
        layout = shown.evaluate_all("els=>els.map(x=>{let r=x.getBoundingClientRect();return [r.x,r.y,r.height]})")
        assert len({r[0] for r in layout}) == (4 if width >= 1024 else 2), layout
        assert len({r[1] for r in layout}) == (1 if width >= 1024 else 2), layout
        assert len({r[2] for r in layout}) == 1, layout
        next_button = gallery.get_by_role("button",name="Next",exact=True)
        next_button.press("Enter")
        label = gallery.locator("[data-rps-campaign-page-label]")
        expect(label).to_have_text("2 / 2")
        expect(shown).to_have_count(2)
        assert heights() == initial, (width, heights(), initial)
        href = shown.first.get_by_role("link",name="View campaign: Extra 3").get_attribute("href")
        assert page.goto(href).ok
        expect(gallery.get_by_role("dialog",name="Extra 3")).to_be_visible()
        expect(label).to_have_text("2 / 2")
        page.keyboard.press("Escape")
        expect(shown.first.get_by_role("link",name="View campaign: Extra 3")).to_be_focused()
        gallery.get_by_role("button",name="Closed",exact=True).click()
        expect(shown).to_have_count(1)
        assert heights() == initial, (width, heights(), initial)
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
        print(f"PASS {width}px: fixed four-slot gallery, pages/links, unchanged height, paw animation and reduced motion.",flush=True)
        context.close()
    browser.close()
