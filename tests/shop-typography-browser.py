"""Exercise real WordPress options and the storefront against a light-text theme fixture."""
import os
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright

origin = os.environ['RPS_BASE']
assert urlsplit(origin).hostname == '127.0.0.1'
settings = origin + '/wp-admin/admin.php?page=plugin-ui-suite&tab=shop&shop_section=settings&shop_tab=shop'
store = origin + '/shop-scroll-fixture/'
basket = origin + '/shop-type-basket/'
standalone = origin + '/shop-type-product/'


def css(item, **params):
    for k, v in params.items():
        expect(item).to_have_css(k.replace('_', '-'), v)


def variant(browser, admin, width):
    ctx = browser.new_context(viewport={'width': width, 'height': 900},
                              is_mobile=width < 500, has_touch=width < 500)
    ctx.route('**/*', lambda route: route.continue_() if route.request.url.startswith(origin + '/') else route.abort())
    page = ctx.new_page()
    page.set_default_timeout(5000)
    try:
        def save(**fields):
            admin.goto(settings)
            for label, value in fields.items():
                field = admin.get_by_label(label, exact=True)
                if label in ('Shop font','Shop background'):
                    field.select_option(value)
                else:
                    field.fill(value)
            with admin.expect_response(lambda r: urlsplit(r.url).path.endswith('/options.php')
                                       and r.request.method == 'POST') as response:
                admin.get_by_role('button',name='Save shop settings',exact=True).click()
            assert response.value.status == 302
            admin.wait_for_url(lambda url: 'settings-updated=' in url)
            admin.goto(settings)
            for label, value in fields.items():
                expect(admin.get_by_label(label,exact=True)).to_have_value(value)

        def visit(url, selector):
            assert page.goto(url).ok
            shop = page.locator(selector)
            expect(shop).to_be_visible()
            return shop

        def layout(item):
            assert item.evaluate('(el) => el.scrollWidth <= el.clientWidth + 1')
            assert page.evaluate('document.documentElement.scrollWidth <= innerWidth + 1')

        save(**{'Shop font':'website','Body text size':'','Main heading size':'','Body text colour':'',
                'Heading colour':'','Secondary text colour':'','Primary button colour':'','Secondary button colour':'',
                'Shop background':'inherit','Custom background colour':''})
        shop = visit(store,'.ssshop-catalogue')
        host = page.locator('#shop-host-control')
        css(host,color='rgb(247, 247, 247)')
        css(shop.locator('.ssshop-header h2'),color='rgb(64, 18, 104)')
        card = shop.locator('.ssshop-card').first
        css(card.locator('.ssshop-content > p'),color='rgb(36, 36, 36)')
        css(card.locator('.ssshop-title-open'),color='rgb(64, 18, 104)')
        css(card.locator('.ssshop-content > .ssshop-type'),color='rgb(81, 71, 83)')

        save(**{'Shop font':'serif','Body text size':'21','Main heading size':'36','Body text colour':'#1a3240',
                'Heading colour':'#38506c','Secondary text colour':'#403452','Primary button colour':'#febc0f',
                'Secondary button colour':'#183d4e'})
        shop = visit(store,'.ssshop-catalogue')
        css(shop, font_size='21px',color='rgb(26, 50, 64)')
        assert 'Georgia' in shop.evaluate('(el) => getComputedStyle(el).fontFamily')
        css(shop.locator('.ssshop-header h2'),font_size='36px',color='rgb(56, 80, 108)')
        assert 'Georgia' in shop.locator('.ssshop-header h2').evaluate('(el) => getComputedStyle(el).fontFamily')
        card = shop.locator('.ssshop-card').first
        css(card.locator('.ssshop-content > p'),font_size='21px',color='rgb(26, 50, 64)')
        css(card.locator('.ssshop-content > .ssshop-type'),color='rgb(64, 52, 82)')
        primary = card.locator('.ssshop-personalise')
        css(primary,background_color='rgb(254, 188, 15)',color='rgb(0, 0, 0)')
        css(shop.get_by_role('button',name='Physical',exact=True),background_color='rgb(24, 61, 78)',color='rgb(255, 255, 255)')
        css(host,color='rgb(247, 247, 247)')
        layout(shop)
        primary.click()
        dialog = page.get_by_role('dialog')
        expect(dialog).to_be_visible()
        assert dialog.evaluate('(el) => el.parentElement === document.body')
        css(dialog.locator('.ssshop-modal-head h2'),color='rgb(56, 80, 108)')
        css(dialog.locator('input[name="recipient_name"]'),font_size='21px',color='rgb(26, 50, 64)')
        css(dialog.locator('.ssshop-secondary').first,background_color='rgb(24, 61, 78)',color='rgb(255, 255, 255)')
        css(dialog.locator('.ssshop-add'),background_color='rgb(254, 188, 15)',color='rgb(0, 0, 0)')
        dialog.get_by_role('button',name='Close personalisation').click()
        expect(dialog).to_be_hidden()
        css(visit(basket,'.ssshop-basket').locator('.ssshop-checkout'),
            background_color='rgb(254, 188, 15)',color='rgb(0, 0, 0)')
        css(visit(standalone,'.ssshop-grid').locator('.ssshop-content > p'),color='rgb(26, 50, 64)')

        save(**{'Body text colour':'#f9f9f9','Heading colour':'#f9f9f9','Secondary text colour':'#f9f9f9',
                'Shop background':'custom','Custom background colour':'#401268'})
        shop = visit(store,'.ssshop-catalogue')
        css(shop,background_color='rgb(64, 18, 104)',color='rgb(249, 249, 249)')
        css(shop.locator('.ssshop-header h2'),color='rgb(249, 249, 249)')
        css(shop.locator('.ssshop-card .ssshop-content > p').first,color='rgb(36, 36, 36)')
        css(shop.locator('.ssshop-card .ssshop-title-open').first,color='rgb(64, 18, 104)')
        print(f'PASS {width}px: hostile theme colours isolated; saved typography and button palettes apply to the storefront, single product, dialog and basket; light-on-light text falls back on the cards.',flush=True)
    finally:
        ctx.close()


with sync_playwright() as playwright:
    browser = playwright.webkit.launch(executable_path=os.environ['RPS_WEBKIT'])
    ctx = browser.new_context()
    ctx.route('**/*', lambda route: route.continue_() if route.request.url.startswith(origin + '/') else route.abort())
    page = ctx.new_page()
    page.goto(origin + '/wp-login.php')
    page.locator('#user_login').fill('fixtureadmin')
    page.locator('#user_pass').fill('fixture-only-password')
    with page.expect_response(lambda r: urlsplit(r.url).path == '/wp-login.php' and r.request.method == 'POST') as login:
        page.locator('#wp-submit').click()
    assert login.value.status == 302
    page.wait_for_url(lambda url: urlsplit(url).path.startswith('/wp-admin/'))
    assert page.goto(settings).ok
    for width in (1280,390,320):
        variant(browser, page, width)
    browser.close()
