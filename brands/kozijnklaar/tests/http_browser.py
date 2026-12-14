"""Serve only the brand public root and verify real browser network and download."""
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from threading import Thread
from tempfile import TemporaryDirectory
from playwright.sync_api import sync_playwright

root = Path(__file__).resolve().parents[1] / "public"
server = ThreadingHTTPServer(("127.0.0.1", 0), partial(SimpleHTTPRequestHandler, directory=str(root)))
thread = Thread(target=server.serve_forever, daemon=True)
thread.start()
origin = f"http://127.0.0.1:{server.server_port}"
try:
    with sync_playwright() as p:
        browser = p.chromium.launch()
        page = browser.new_page(viewport={"width": 1440, "height": 1000}, accept_downloads=True)
        unexpected, errors = [], []
        page.on("pageerror", lambda e: errors.append(str(e)))
        def route(r):
            if r.request.url.startswith(origin + "/") and r.request.method == "GET":
                r.continue_()
            else:
                unexpected.append((r.request.method, r.request.url))
                r.abort()
        page.route("**/*", route)
        assert page.goto(origin + "/").status == 200
        assert page.locator(".hero-visual img").evaluate("e => e.complete && e.naturalWidth > 0")
        assert page.locator("#preview-area").inner_text() == "2,10 m²"
        page.locator('[data-product="schuifpui"]').click()
        page.locator("#width").fill("3000")
        page.locator("#design-quantity").fill("2")
        page.locator("#design-location").fill("Woonkamer")
        page.locator("#config-form button[type=submit]").click()
        assert page.locator("#aanvraag").is_visible()
        assert page.locator("#project-list li").count() == 1
        page.locator("#new-design").click()
        page.locator('[data-product="deur"]').click()
        page.locator("#design-location").fill("Entree")
        page.locator("#config-form button[type=submit]").click()
        assert page.locator("#project-list li").count() == 2
        assert "3 elementen" in page.locator("#project-total").inner_text()
        assert "15,40 m²" in page.locator("#project-total").inner_text()
        page.get_by_role("button", name="Bewerk ontwerp 1", exact=True).click()
        assert page.locator("#width").input_value() == "3000"
        assert page.locator("#design-quantity").input_value() == "2"
        assert page.locator("#design-location").input_value() == "Woonkamer"
        page.locator("#width").fill("3100")
        page.locator("#config-form button[type=submit]").click()
        assert page.locator("#project-list li").count() == 2
        assert "15,84 m²" in page.locator("#project-total").inner_text()
        page.locator("#new-design").click()
        page.locator("#config-form button[type=submit]").click()
        assert page.locator("#project-list li").count() == 3
        page.get_by_role("button", name="Verwijder ontwerp 3", exact=True).click()
        assert page.locator("#project-list li").count() == 2
        assert "15,84 m²" in page.locator("#project-total").inner_text()
        page.locator("#review-project").click()
        for name, value in [("dimensions", "yes"), ("photos", "unknown"), ("flexible", "yes"), ("clear", "no")]:
            page.locator(f'input[name="benefit_{name}"][value="{value}"] + span').click()
        assert page.locator("#benefit-points").inner_text() == "40 / 100 punten"
        assert page.locator("#benefit-discount").inner_text() == "2%"
        with page.expect_download() as info:
            page.locator("#request-form button[type=submit]").click()
        download = info.value
        assert download.suggested_filename == "kozijn-klaar-testaanvraag.txt"
        with TemporaryDirectory() as tmp:
            target = Path(tmp) / download.suggested_filename
            download.save_as(target)
            contents = target.read_text(encoding="utf-8")
            assert "3100 × 2200 mm" in contents
            assert "1000 × 2200 mm" in contents
            assert "ONTWERP 1" in contents and "ONTWERP 2" in contents and "ONTWERP 3" not in contents
            assert "Woonkamer" in contents and "Entree" in contents
            assert "Totaal aantal elementen: 3" in contents
            assert "Indicatief totaaloppervlak: 15,84 m²" in contents
            assert "Geen gegevens naar CompanyControl verstuurd." in contents
            assert "Voorbereidingsscore: 40 / 100 punten" in contents
            assert "Voorbeeldkorting (geen toegekende korting): 2%" in contents
            assert "Kunnen de gekozen kozijnen in één werkfase worden geplaatst? Niet beantwoord" in contents
            assert "Geen recht op korting." in contents
        assert page.goto(origin + "/privacy.html").status == 200
        assert "Privacy" in page.title()
        assert not unexpected, unexpected
        assert not errors, errors
        browser.close()
    print("KOZIJNKLAAR_HTTP_BROWSER_DOWNLOAD=PASS")
finally:
    server.shutdown()
    server.server_close()
