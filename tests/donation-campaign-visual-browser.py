"""Compare real fixture shortcodes using the same image, theme, and viewport."""
import os
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]
parts = urlsplit(base)
assert parts.scheme == "http" and parts.hostname == "127.0.0.1" and parts.port
out = Path(os.environ["RPS_CAMPAIGN_VISUAL_OUT"])
out.mkdir(parents=True, exist_ok=True)
color = "#401268"
photo = """<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 640">
<defs><linearGradient id="sky" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#f7e8ed"/><stop offset="1" stop-color="#e0afad"/></linearGradient></defs>
<rect width="640" height="640" fill="url(#sky)"/>
<path d="M145 403C144 327 153 261 188 244L176 123 264 200C307 187 341 187 380 201L464 124 450 254C495 304 509 382 484 442C451 533 182 533 145 403Z" fill="#593e48"/>
<path d="M255 352h32m71 0h32m-84 57 17 9 17-9" stroke="#f9eedb" stroke-width="11" stroke-linecap="round" fill="none"/>
</svg>"""

def local(route):
    url = urlsplit(route.request.url)
    if (url.scheme, url.netloc) != (parts.scheme, parts.netloc):
        return route.abort()
    if "animal-image" in route.request.url or url.path.startswith("/campaign-visual-fixture"):
        return route.fulfill(body=photo, content_type="image/svg+xml")
    return route.continue_()

def styles(locator, *keys):
    return locator.evaluate("(v, keys) => Object.fromEntries(keys.map(k => [k, getComputedStyle(v).getPropertyValue(k)]))", keys)

def equal(left, right, *keys):
    a, b = styles(left, *keys), styles(right, *keys)
    assert a == b, (keys, a, b)

def read_box(el):
    result = el.bounding_box()
    assert result and result["width"] > 0 and result["height"] > 0
    return result

def visit(page, fixture):
    response=page.goto(f"{base}/?page_id={os.environ[fixture]}", wait_until="domcontentloaded")
    assert response and response.ok
    page.evaluate("document.fonts.ready")

with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    for width in (1440, 390, 320):
        touch = width < 500
        context = browser.new_context(viewport={"width":width,"height":850}, is_mobile=touch, has_touch=touch)
        context.route("**/*", local)
        context.add_init_script("Object.defineProperty(navigator, 'clipboard', {value:{writeText: async (value) => {window.fixtureCopiedLink = value;}}})")
        approved = context.new_page()
        campaign = context.new_page()
        visit(approved, "RPS_ANIMAL_VISUAL_PAGE")
        visit(campaign, "RPS_CAMPAIGN_VISUAL_PAGE")
        cat = approved.locator("#asm-adoptables-widget .rps-animal-card").first
        card = campaign.locator(".rps-campaign-card:visible").first
        expect(cat.get_by_role("heading", name="Mittens")).to_be_visible()
        expect(card.get_by_role("heading", name="Vet Appeal")).to_be_visible()
        equal(cat,card,"border-top-left-radius","border-top-width","border-top-color","background-color")
        equal(cat.locator(".rps-card-name"),card.locator(".rps-card-name"),"font-family","font-size","color")
        equal(cat.locator(".rps-card-details"),card.locator(".rps-card-details"),"padding-top","padding-left","padding-right","padding-bottom")
        equal(cat.locator(".rps-card-media"),card.locator(".rps-card-media"),"border-top-left-radius","aspect-ratio")
        equal(cat.locator(".rps-card-media img"),card.locator(".rps-card-media img"),"object-fit")
        for page, selector in ((approved,"#asm-grid .rps-card-media img"),(campaign,".rps-campaign-card:visible .rps-card-media img")):
            page.wait_for_function("(selector) => !!document.querySelector(selector)?.naturalWidth", arg=selector.replace(":visible",""))
        for el in (cat.locator(".rps-card-media"),card.locator(".rps-card-media")):
            box=read_box(el)
            assert abs(box["width"]-box["height"]) <= 2, box
        gauge=read_box(card.get_by_role("progressbar"))
        assert gauge["width"] >= 5*gauge["height"], gauge
        expect(card.get_by_role("progressbar")).to_have_attribute("aria-valuenow","14")
        fill=read_box(card.get_by_role("progressbar").locator("span"))
        assert 0.10 < fill["width"]/gauge["width"] < 0.18, (fill,gauge)
        open_campaign=card.locator('[data-rps-campaign-open][aria-label="View campaign: Vet Appeal"]')
        assert read_box(open_campaign)["height"] >= 44
        for page in (approved,campaign):
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
        if width in (1440,390):
            cat.screenshot(path=out/f"{width}-approved-card.png", animations="disabled")
            card.screenshot(path=out/f"{width}-campaign-card.png", animations="disabled")
        cat_open=cat.get_by_role("link",name="Open Mittens")
        (cat_open.tap() if touch else cat_open.press("Enter"))
        (open_campaign.tap() if touch else open_campaign.press("Enter"))
        cat_panel = approved.locator("#asm-modal-panel")
        dlg = campaign.get_by_role("dialog",name="Vet Appeal")
        panel=dlg.locator(".rps-dialog-panel")
        expect(cat_panel).to_be_visible()
        expect(dlg).to_be_visible()
        equal(cat_panel,panel,"border-top-width","border-top-color","border-top-left-radius","border-top-right-radius","background-color")
        first, second = read_box(cat_panel), read_box(panel)
        assert all(abs(first[key] - second[key]) <= 2 for key in ("width","height")), (first,second)
        cat_header=cat_panel.locator(".rps-dialog-header")
        header=panel.locator(".rps-dialog-header")
        equal(cat_header,header,"background-color","padding-top","padding-left","padding-bottom","border-bottom-width","border-bottom-color","border-bottom-right-radius")
        equal(cat_header.locator("#asm-modal-name"),header.get_by_role("heading"),"font-family","font-size","line-height","color")
        equal(cat_panel.locator("#asm-modal-media-col > .relative"),panel.locator(".rps-campaign-dialog-media > .relative"),"border-top-width","border-top-color","border-top-left-radius","border-top-right-radius","aspect-ratio")
        for page, selector in ((approved,"#asm-modal-mainimg"),(campaign,".rps-campaign-dialog[open] .rps-campaign-dialog-media img")):
            page.wait_for_function("(selector) => !!document.querySelector(selector)?.naturalWidth", arg=selector)
        close=header.get_by_role("button",name="Close campaign")
        equal(cat_header.get_by_role("button",name="Close", exact=True),close,"background-color","border-top-width","border-top-color","border-top-left-radius","color")
        close_box=read_box(close)
        assert close_box["width"]>=44 and close_box["height"]>=44, close_box
        expect(close).to_be_focused()
        progress=dlg.get_by_role("progressbar")
        modal_gauge=read_box(progress)
        assert modal_gauge["width"] >= 5*modal_gauge["height"], modal_gauge
        modal_fill=read_box(progress.locator("span"))
        assert 0.10 < modal_fill["width"]/modal_gauge["width"] < 0.18, (modal_fill,modal_gauge)
        assert dlg.locator(".plugin-payments-campaign-image").count() == 0
        overview = dlg.locator(".rps-campaign-dialog-overview")
        details = dlg.locator(".rps-campaign-dialog-details")
        donation = details.locator(".plugin-payments-widget")
        assert styles(donation, "border-top-width", "border-bottom-width", "border-radius", "box-shadow") == {"border-top-width":"0px","border-bottom-width":"0px","border-radius":"0px","box-shadow":"none"}
        expect(overview.get_by_text("Care for cats in foster", exact=False)).to_be_visible()
        expect(details.get_by_text("Care for cats in foster", exact=False)).to_have_count(0)
        assert overview.evaluate("node => {const photo = node.querySelector('.rps-campaign-dialog-media'), progress = node.querySelector('.rps-campaign-dialog-info'), desc = node.querySelector('.rps-campaign-dialog-description'); return !!(photo.compareDocumentPosition(progress) & Node.DOCUMENT_POSITION_FOLLOWING) && !!(progress.compareDocumentPosition(desc) & Node.DOCUMENT_POSITION_FOLLOWING);}")
        if touch:
            assert styles(overview, "overflow-y")["overflow-y"] == "visible"
            assert styles(details, "overflow-y")["overflow-y"] == "visible"
            assert styles(dlg.locator(".rps-campaign-dialog-scroll"), "overflow-y")["overflow-y"] == "auto"
        else:
            assert styles(overview,"overflow-y")["overflow-y"] == "auto"
            assert styles(details,"overflow-y","border-left-width") == {"overflow-y":"auto","border-left-width":"1px"}
            overview.evaluate("node => {const block=document.createElement('p'); block.style.height='1000px'; node.append(block); node.scrollTop=80;}")
            details.evaluate("node => {const block=document.createElement('p'); block.style.height='1000px'; node.append(block);}")
            assert overview.evaluate("node => node.scrollTop") == 80 and details.evaluate("node => node.scrollTop") == 0
            details.evaluate("node => node.scrollTop=100")
            assert overview.evaluate("node => node.scrollTop") == 80 and details.evaluate("node => node.scrollTop") == 100
            for column in (overview, details):
                column.evaluate("node => {node.lastElementChild.remove(); node.scrollTop=0;}")
        share=header.get_by_role("button",name="Copy link to this campaign")
        assert read_box(share)["height"]>=44
        (share.tap() if touch else share.press("Enter"))
        expect(header.get_by_role("status")).to_have_text("Link copied")
        assert campaign.evaluate("window.fixtureCopiedLink") == open_campaign.get_attribute("href")
        thumbs = overview.get_by_role("button",name="Show photo 2")
        if os.environ.get("RPS_CAMPAIGN_MULTI_PHOTO"):
            expect(thumbs).to_have_count(1)
            (thumbs.tap() if touch else thumbs.press("Enter"))
            expect(thumbs).to_have_attribute("aria-current","true")
            expect(overview.locator("[data-rps-campaign-main-photo]")).to_have_attribute("src",base+"/campaign-visual-fixture-2.svg")
            expect(card.locator(".rps-card-media img")).to_have_attribute("src",base+"/campaign-visual-fixture.svg")
        if width in (1440,390):
            approved.screenshot(path=out/f"{width}-approved-dialog.png", animations="disabled")
            campaign.screenshot(path=out/f"{width}-campaign-dialog.png", animations="disabled")
        if touch: close.tap()
        else: campaign.keyboard.press("Escape")
        expect(dlg).to_be_hidden()
        expect(open_campaign).to_be_focused()
        print(f"PASS {width}px campaign vs approved gallery: shared card radius, border, photo crop, label typography/insets, and dialog frame, header, photo and close treatment; horizontal 14% gauges on both cards and dialogs",flush=True)
        context.close()
    browser.close()
