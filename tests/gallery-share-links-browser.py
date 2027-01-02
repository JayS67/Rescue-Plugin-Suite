"""Exercise shared cat profiles with a disposable WordPress/ASM fixture."""
import os
from subprocess import check_call
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright

base = os.environ["RPS_BASE"]
assert urlsplit(base).hostname == "127.0.0.1"

def wp(*args):
    check_call([os.environ["RPS_PHP"], os.environ["RPS_WP_CLI"], "--allow-root",
                "--path=" + os.environ["RPS_WP_PATH"], *args])

adopted_page = "/rescue/success-stories/"
available_page = "/rescue/find-a-cat/"
slug = "mittens-test-42/"

def restrict(route):
    if urlsplit(route.request.url).netloc != urlsplit(base).netloc:
        return route.abort()
    if "/animal-image?" in route.request.url:
        return route.fulfill(content_type="image/svg+xml", body='<svg xmlns="http://www.w3.org/2000/svg" width="400" height="400"/>')
    return route.continue_()

with sync_playwright() as p:
    browser = p.webkit.launch(executable_path=os.environ["RPS_WEBKIT"])
    context = browser.new_context(viewport={"width":1440, "height":850})
    context.add_init_script("""Object.defineProperty(navigator, 'share', {value: () => {window.nativeShareOpened=true; return Promise.resolve();}});
    Object.defineProperty(navigator, 'clipboard', {value: {writeText: url => {window.sharedCatUrl=url; return Promise.resolve();}}});""")
    context.route("**/*", restrict)
    page = context.new_page()
    wp("option", "update", "rps_fixture_state", "adopted")
    # Simulate the old configured adopted URL after the display page was renamed.
    wp("eval", '$s=Plugin_UI_Suite_Plugin::get_settings();$s["global"]["adopted_page_url"]=home_url("/old-stories-missing/");update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);wp_trash_post(get_page_by_path("happy-tails")->ID);')
    assert page.goto(base + adopted_page).status == 200
    card = page.locator('#asm-plugin-grid a[data-animalid="42"]')
    expect(card.locator(".rps-card-link")).to_have_text(card.locator(".rps-card-name").inner_text() + "’s story")
    card.click()
    modal = page.locator("#asm-plugin-modal")
    expect(modal).to_be_visible()
    expect(modal.get_by_text("My Story", exact=True)).to_be_visible()
    hint = modal.locator("#asm-plugin-modal-scroll-hint")
    expect(hint).to_be_hidden()
    page.set_viewport_size({"width":820, "height":850})
    expect(hint).to_be_visible()
    page.set_viewport_size({"width":390, "height":850})
    expect(hint).to_be_visible()
    modal.locator("#asm-plugin-modal-share").click()
    expect(modal.locator("#asm-plugin-modal-share-text")).to_have_text("Link copied")
    assert not page.evaluate("!!window.nativeShareOpened")
    shared = page.evaluate("window.sharedCatUrl")
    assert shared == base + adopted_page + slug, shared
    assert page.goto(shared).status == 200
    expect(modal).to_be_visible()
    page.keyboard.press("Escape")
    expect(modal).to_be_hidden()
    expect(page.locator(".rps-public-profile")).to_have_count(0)
    assert page.url == base + adopted_page
    # The adopted link (including the stale historic path) follows the same cat
    # to Adoptables after a return, then the Adoptables link follows it back.
    wp("option", "update", "rps_fixture_state", "available")
    for old in (shared, base + "/old-stories-missing/" + slug, base + "/happy-endings/?adopted=42"):
        assert page.goto(old).status == 200
        assert page.url == base + available_page + slug
        expect(page.locator("#asm-modal-name")).to_have_text("Mittens")
        expect(page.locator("#asm-modal").get_by_text("My Story", exact=True)).to_be_visible()
        expect(page.locator(".rps-public-profile")).to_have_count(0)
        page.keyboard.press("Escape")
        expect(page.locator("#asm-modal")).to_be_hidden()
        expect(page.locator(".rps-public-profile")).to_have_count(0)
        assert page.url == base + available_page
    nojs = browser.new_page(java_script_enabled=False)
    assert nojs.goto(base + available_page + slug).status == 200
    expect(nojs.locator(".rps-public-profile")).to_contain_text("Fixture animal")
    expect(nojs.locator('head link[rel="canonical"]')).to_have_attribute("href", base + available_page + slug)
    nojs.close()
    wp("option", "update", "rps_fixture_state", "adopted")
    assert page.goto(base + available_page + slug).status == 200
    assert page.url == shared
    expect(modal).to_be_visible()
    print("PASS: adopted Share button; stale and legacy URLs; both status moves; no duplicate on close; no-JS story/canonical; My Story; desktop/tablet/mobile hint.")
    browser.close()
