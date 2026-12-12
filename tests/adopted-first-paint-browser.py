"""Disposable WordPress: compare server paint and interactive gallery at common widths."""
import base64
import os
import re
from urllib.request import urlopen
from playwright.sync_api import expect, sync_playwright

origin = os.environ['RPS_BASE']
def route(request):
    url=request.request.url
    if not url.startswith(origin + '/'):
        request.abort()
    elif '/animal-image?' in url:
        request.fulfill(content_type='image/gif', body=base64.b64decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'))
    else:
        request.continue_()
def columns(node):
    return len(node.evaluate("el => getComputedStyle(el).gridTemplateColumns.trim().split(/ +/)"))
def colour(node, name):
    return node.evaluate(f"el => getComputedStyle(el).{name}")
with sync_playwright() as pw:
    browser = pw.webkit.launch(executable_path=os.environ['RPS_WEBKIT'])
    address = origin + '/happy-tails/'
    with urlopen(address, timeout=8) as response:
        static_html = re.sub(r'<script\b[^>]*>.*?</script\s*>', '', response.read().decode('utf-8'), flags=re.I | re.S)
    for width, expected in ((1440,4),(390,2)):
        frame={}
        for js in (False,True):
            with browser.new_context(viewport={'width':width,'height':900}) as ctx:
                ctx.route('**/*',route)
                if not js:
                    ctx.route(address, lambda request: request.fulfill(content_type='text/html; charset=utf-8', body=static_html))
                page=ctx.new_page()
                page.set_default_timeout(7000)
                assert page.goto(origin+'/happy-tails/').ok
                grid=page.locator('#asm-plugin-grid')
                head=grid.locator('.rps-card-name').first
                expect(head).to_have_text('Fictional story 8')
                if js:
                    expect(grid).to_have_attribute('aria-busy','false')
                expect(grid.locator('.rps-card-name').nth(1)).to_have_text('Fictional story 7')
                assert columns(grid)==expected,(width,js,columns(grid))
                expected_location=grid.locator('.rps-animal-card').nth(1).bounding_box()
                first_location=grid.locator('.rps-animal-card').first.bounding_box()
                assert abs(expected_location['y']-first_location['y'])<2 and expected_location['x']>first_location['x']
                frame[js]=(head.inner_text(),columns(grid))
                if js:
                    assert page.reload(wait_until='domcontentloaded', timeout=15000).ok
                    expect(grid).to_have_attribute('aria-busy','false')
                    expect(head).to_have_text('Fictional story 8')
                    assert columns(grid)==expected
        assert frame[False]==frame[True]
        print(f'PASS first paint and after reload: newest story first, {expected} columns at {width}px')
    with browser.new_context(reduced_motion='reduce') as ctx:
        ctx.route('**/*',route)
        page=ctx.new_page()
        assert page.goto(origin+'/featured/').ok
        button=page.locator('.rps-featured-link').first
        expect(button).to_be_visible()
        assert colour(button,'color')=='rgb(81, 37, 121)'
        assert colour(button,'backgroundColor')=='rgb(254, 188, 15)'
        assert page.goto(origin+'/adopt/').ok
        adopt=page.locator('#asm-apply-toggle-top')
        assert colour(adopt,'color')=='rgb(81, 37, 121)'
        assert colour(adopt,'backgroundColor')=='rgb(254, 188, 15)'
        assert page.goto(origin+'/shop-scroll-fixture/').ok
        shop=page.locator('.ssshop-personalise').first
        expect(shop).to_be_visible()
        assert colour(shop,'color')=='rgb(81, 37, 121)'
        assert colour(shop,'backgroundColor')=='rgb(255, 189, 89)'
        assert page.goto(origin+'/button-palette-fixture/').ok
        selected = page.locator('.plugin-payments-widget button.is-active').first
        expect(selected).to_be_visible()
        expect(selected).to_have_css('color','rgb(81, 37, 121)')
        expect(selected).to_have_css('background-color','rgb(254, 188, 15)')
        print('PASS brand purple ink on yellow Featured, Apply, Shop and Donation controls.')
