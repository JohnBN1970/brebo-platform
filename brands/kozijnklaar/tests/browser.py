"""Offline rendering and interaction checks; no live network or test data transmission.
Requires Python BeautifulSoup, Playwright and Chromium.
Uses inlined assets for rendering when browser network access is restricted.
"""
from pathlib import Path
from playwright.sync_api import sync_playwright
from bs4 import BeautifulSoup
import base64, mimetypes, shutil, os

output = Path(os.environ.get('KOZIJN_TEST_OUTPUT', 'test-output'))
output.mkdir(parents=True, exist_ok=True)

root = Path(__file__).resolve().parents[1] / 'public'

def render(page, name='index.html'):
    soup=BeautifulSoup((root/name).read_text(encoding='utf-8'), 'html.parser')
    for link in soup.select('link[rel=stylesheet]'):
        style=soup.new_tag('style'); style.string=(root/link['href']).read_text(); link.replace_with(style)
    for link in soup.select('link[rel=icon]'):
        link.decompose()
    for img in soup.select('img[src]'):
        path=root/img['src']; img['src']=f'data:{mimetypes.guess_type(path)[0]};base64,{base64.b64encode(path.read_bytes()).decode()}'
    scripts=[]
    for script in soup.select('script[src]'):
        scripts.append((root/script['src']).read_text()); script.decompose()
    page.set_content(str(soup),wait_until='load')
    for script in scripts: page.add_script_tag(content=script)
    page.evaluate('''() => {
      document.addEventListener('click', e => {
        const a = e.target.closest('a');
        if (a && a.getAttribute('href')?.startsWith('#')) {
          e.preventDefault();
          document.querySelector(a.getAttribute('href'))?.scrollIntoView();
        }
      });
    }''')

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=shutil.which('chromium'), args=['--no-sandbox'])
    page = browser.new_page(viewport={'width':1440,'height':1000})
    errors, external = [], []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.on('request', lambda r: external.append(r.url) if not r.url.startswith(('data:','about:','blob:')) else None)
    render(page)
    van = page.locator('#scroll-van-vehicle')
    assert van.count() == 1
    assert page.locator('.scroll-van__parking').count() == 1
    assert page.locator('.scroll-van__smoke i').count() == 3
    assert page.locator('#scroll-van').evaluate("e => getComputedStyle(e).position") == 'fixed'
    assert page.locator('#scroll-van').evaluate("e => getComputedStyle(e).pointerEvents") == 'none'
    page.evaluate('window.scrollTo(0, 0)')
    page.wait_for_timeout(60)
    van_start = van.bounding_box()['x']
    page.evaluate('window.scrollTo(0, document.documentElement.scrollHeight)')
    page.wait_for_timeout(100)
    van_end_box = van.bounding_box()
    assert van_end_box['x'] > van_start + 500
    assert van_end_box['x'] + van_end_box['width'] <= 1440
    assert page.locator('#scroll-van').evaluate("e => e.classList.contains('is-driving')")
    assert page.locator('#scroll-van').get_attribute('data-scroll-progress') == '1.000'
    page.evaluate('window.scrollTo(0, 0)')
    page.wait_for_timeout(60)
    assert page.title() == 'Kozijn Klaar | Klik. Klak. Klaar.'
    assert ' '.join(page.locator('.hero h1').inner_text().split()) == 'Klik. Klak. Klaar.'
    assert page.locator('.header .brand-name small').inner_text() == 'KLIK. KLAK. KLAAR.'
    assert page.locator('.footer-brand .brand-name small').inner_text() == 'KLIK. KLAK. KLAAR.'
    assert page.locator('.brand-panel p').inner_text() == 'Klik. Klak. Klaar.'
    assert page.locator('.quick-grid strong').all_inner_texts() == ['Klik', 'Klak', 'Klaar']
    assert page.locator('.quick-grid small').all_inner_texts() == ['Kies je kozijn online', 'Laat je kozijn plaatsen', 'Geniet van het resultaat']
    assert page.locator('#preview-area').inner_text() == '2,10 m²'
    def geometry():
        return page.locator('[data-frame-outline]').evaluate("e => [Number(e.getAttribute('width')), Number(e.getAttribute('height'))]")
    def money(selector):
        return float(page.locator(selector).inner_text().split(' (')[0].replace('€','').replace('\xa0','').replace(' ','').replace('.','').replace(',','.'))
    initial_price = money('#kk-config-price')
    page.locator('#width').fill('800')
    assert money('#kk-config-price') < initial_price
    page.locator('#width').fill('1500')
    assert money('#kk-config-price') == initial_price
    initial = geometry()
    assert initial == [75, 70]
    page.locator('#width').fill('3000')
    page.locator('#height').fill('2800')
    assert geometry() == [150, 140]
    assert page.locator('[data-scale-bar]').evaluate("e => Number(e.getAttribute('x2'))-Number(e.getAttribute('x1'))") == 50
    page.locator('#scale-mode').select_option('detail')
    assert geometry() != [150, 140]
    assert page.locator('[data-scale-bar]').count() == 0
    page.locator('#scale-mode').select_option('fixed')
    assert geometry() == [150, 140]
    page.locator('#width').fill('1500')
    page.locator('#height').fill('1400')
    assert page.locator('.hero-visual img').evaluate('e=>e.naturalWidth')>0
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
    page.screenshot(path=str(output / 'kozijn-klaar-desktop.png'),full_page=True, animations='disabled')
    page.locator('[data-product="schuifpui"]').click()
    assert page.locator('#width').input_value() == '2800'
    assert page.locator('#height').input_value() == '2200'
    page.locator('#width').fill('3000')
    assert page.locator('#preview-area').inner_text() == '6,60 m²'
    page.locator('#layout').select_option('slide3')
    page.locator('.swatches label').filter(has_text='Zwart').click()
    assert page.locator('#preview-title').inner_text() == 'Schuifpui · Zwart'
    page.locator('#width').fill('0')
    assert page.locator('#preview-area').inner_text()=='—'
    page.locator('#width').fill('3000')
    page.locator('#config-form button[type="submit"]').click()
    assert page.locator('#aanvraag').is_visible()
    assert 'Drie delen' in page.locator('#request-summary').inner_text()
    assert page.locator('#benefit-points').inner_text() == '0 / 100 punten'
    assert page.locator('#benefit-discount').inner_text() == '0%'
    assert page.locator('#benefit-answered').inner_text() == '0 van 5 vragen beantwoord.'
    def answer(name,value):
        page.locator('input[name="benefit_'+name+'"][value="'+value+'"] + span').click()
    answer('dimensions','yes')
    assert not page.locator('#kk-photo-files').is_visible()
    answer('photos','yes')
    assert page.locator('#kk-photo-files').is_visible()
    page.locator('#kk-photo-files').set_input_files({'name':'test.png','mimeType':'image/png','buffer':b'test'})
    assert '1 foto' in page.locator('#kk-photo-status').inner_text()
    answer('photos','no')
    assert not page.locator('#kk-photo-files').is_visible()
    assert page.locator('#kk-photo-files').evaluate('e=>e.files.length') == 0
    answer('flexible','unknown')
    assert page.locator('#benefit-points').inner_text() == '20 / 100 punten'
    assert page.locator('#benefit-discount').inner_text() == '1%'
    assert page.locator('#benefit-answered').inner_text() == '3 van 5 vragen beantwoord.'
    answer('dimensions','no')
    assert page.locator('#benefit-discount').inner_text() == '0%'
    for name in ['dimensions','photos','combined','flexible','clear']:
        answer(name,'yes')
    assert page.locator('#benefit-points').inner_text() == '100 / 100 punten'
    assert page.locator('#benefit-discount').inner_text() == '5%'
    page.locator('#benefit-reset').click()
    assert page.locator('#benefit-discount').inner_text() == '0%'
    assert page.locator('#benefit-answered').inner_text() == '0 van 5 vragen beantwoord.'
    page.locator('#kk-klikvoordeel-open').click()
    assert page.locator('#kk-klikvoordeel-dialog').evaluate('(d)=>d.open')
    assert page.locator('#kk-benefit-order-value').get_attribute('readonly') is not None
    gross = float(page.locator('#kk-benefit-order-value').input_value())
    assert gross > 0
    savings = int(gross * 5 + 0.5) / 100
    net = round(gross - savings, 2)
    for step in range(5):
        page.locator('#kk-benefit-options label').filter(has_text='Ja').click()
        if step == 1:
            assert page.locator('#kk-photo-dialog-slot #kk-photo-files').is_visible()
            page.locator('#kk-photo-files').set_input_files({'name':'wizard.jpg','mimeType':'image/jpeg','buffer':b'test'})
            assert '1 foto' in page.locator('#kk-photo-status').inner_text()
        if page.locator('#kk-benefit-next').inner_text() != 'Bekijk mijn voordeel':
            page.locator('#kk-benefit-next').click()
    page.locator('#kk-benefit-next').click()
    assert page.locator('#kk-benefit-result-rate').inner_text() == '5%'
    assert money('#kk-benefit-result-euros') == savings
    assert money('#kk-benefit-result-total') == net
    assert page.locator('#benefit-discount').inner_text() == '5%'
    assert money('#kk-benefit-result-euros') == savings
    assert page.locator('#kk-quote-benefit-total').inner_text().startswith('Prijs na Klikvoordeel:')
    page.locator('#kk-benefit-to-configurator').click()
    assert not page.locator('#kk-klikvoordeel-dialog').evaluate('(d)=>d.open')
    assert page.locator('#kk-photo-request-slot #kk-photo-files').evaluate('e=>e.files.length') == 1
    assert page.locator('#benefit-discount').inner_text() == '5%'
    page.locator('[name=notes]').fill('Fictieve test')
    # Browser policy may deny local file downloads. Inspect the actual generated Blob and filename.
    page.evaluate('''() => {
      const original=URL.createObjectURL;
      URL.createObjectURL = blob => { blob.text().then(x=>window.__downloadText=x); return original.call(URL,blob); };
      const click=HTMLAnchorElement.prototype.click;
      HTMLAnchorElement.prototype.click=function(){if(this.download){window.__downloadName=this.download;return;}return click.call(this);};
    }''')
    page.locator('#request-form button[type="submit"]').click()
    page.wait_for_function('window.__downloadText')
    result=page.evaluate('window.__downloadText')
    assert '3000 × 2200 mm' in result and 'Geen gegevens naar CompanyControl verstuurd.' in result
    assert page.evaluate('window.__downloadName')=='kozijn-klaar-testaanvraag.txt'
    page.locator('#edit-config').click()
    assert not page.locator('#aanvraag').is_visible()
    page.locator('[data-product="deur"]').click()
    assert page.locator('#layout').input_value()=='panel'
    page.locator('#layout').select_option('half')
    assert page.locator('#drawing rect').count()>2
    page.screenshot(path=str(output / 'kozijn-klaar-configurator.png'),animations='disabled')
    reduced=browser.new_page(viewport={'width':900,'height':700},reduced_motion='reduce')
    render(reduced)
    reduced_van=reduced.locator('#scroll-van-vehicle')
    reduced_start=reduced_van.bounding_box()['x']
    reduced.evaluate('window.scrollTo(0, document.documentElement.scrollHeight)')
    reduced.wait_for_timeout(80)
    assert abs(reduced_van.bounding_box()['x']-reduced_start) < 1
    assert not reduced.locator('#scroll-van').evaluate("e => e.classList.contains('is-driving')")
    reduced.close()
    privacy=browser.new_page(viewport={'width':1200,'height':800})
    render(privacy,'privacy.html')
    assert 'Privacy' in privacy.title()
    assert not errors,errors
    assert not external,external
    print('DESKTOP: PAGE / IMAGES / CONFIGURATOR / VALIDATION / SUMMARY BLOB / PRIVACY / NO NETWORK SEND PASS')
    mobile=browser.new_page(viewport={'width':390,'height':844},is_mobile=True,has_touch=True,device_scale_factor=1)
    render(mobile)
    mobile_van=mobile.locator('#scroll-van-vehicle')
    mobile.evaluate('window.scrollTo(0, 0)')
    mobile.wait_for_timeout(60)
    mobile_van_start=mobile_van.bounding_box()['x']
    mobile.evaluate('window.scrollTo(0, document.documentElement.scrollHeight)')
    mobile.wait_for_timeout(100)
    mobile_van_end=mobile_van.bounding_box()
    assert mobile_van_end['x'] > mobile_van_start + 100
    assert mobile_van_end['x'] + mobile_van_end['width'] <= 390
    mobile.evaluate('window.scrollTo(0, 0)')
    mobile.wait_for_timeout(60)
    assert mobile.evaluate('document.documentElement.scrollWidth <= innerWidth')
    mobile.screenshot(path=str(output / 'kozijn-klaar-mobiel.png'),full_page=True,animations='disabled')
    mobile.locator('.menu-toggle').click()
    assert mobile.locator('#main-nav').is_visible()
    mobile.locator('#main-nav a[href="#producten"]').click()
    assert not mobile.locator('#main-nav').is_visible()
    assert mobile.locator('#kk-config-price').is_visible()
    mobile.locator('[data-product="raam"]').click()
    assert mobile.locator('#preview-title').inner_text().startswith('Raam')
    mobile.locator('#config-form button[type="submit"]').click()
    assert mobile.locator('#aanvraag').is_visible()
    mobile.locator('input[name="benefit_dimensions"][value="yes"] + span').click()
    assert mobile.locator('#benefit-discount').inner_text() == '1%'
    mobile.locator('#kk-klikvoordeel-open').click()
    assert mobile.locator('#kk-klikvoordeel-dialog').evaluate('(d)=>d.open')
    mobile.locator('#kk-benefit-options label').filter(has_text='Ja').click()
    assert mobile.locator('#kk-benefit-live-rate').inner_text() == '1%'
    assert mobile.evaluate('document.documentElement.scrollWidth <= innerWidth')
    mobile.locator('#kk-benefit-close').click()
    assert not mobile.locator('#kk-klikvoordeel-dialog').evaluate('(d)=>d.open')
    print('MOBILE: NAVIGATION / NO OVERFLOW / CONFIGURATOR / SUMMARY PASS')
    browser.close()
