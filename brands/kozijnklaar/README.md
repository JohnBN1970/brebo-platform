# Kozijn Klaar | testwebsite v1

Zelfstandige, statische consumentenwebsite voor het merk Kozijn Klaar op `test.kozijnthuis.nl`. De homepage bevat het originele logo en de goedgekeurde bedrijfsgebouwvisualisatie (zichtbaar benoemd als toekomstbeeld), responsive productoverzicht, interactieve configurator, proces, FAQ en privacy-informatie voor de testomgeving.

## Bron en release

GitHub is de canonieke bron vanaf deze import. `public/` is de volledige statische webroot; de overige bestanden mogen niet publiek worden geserveerd. De originele ZIP blijft herleidbaar in commit `4037720116edbaef51d9f7a4ccb782565873a4de`. De CI controleert bronhashes, browserinteractie en een echte lokale HTTP-download. Automatische VPS-uitrol volgt pas na veilige ontwikkelstraat #252/#253 en een afzonderlijk begrensde deployroute. Alleen `/srv/brebo/kozijnklaar/test` en `test.kozijnthuis.nl` zijn testdoelen. De bewaarde `install-test.sh` is een handmatige beheerdersfallback: voer uitsluitend een afzonderlijk gecontroleerde kopie uit; geen root-SSH in CI. Geen DNS-, productie-, Nginx- of Office-wijzigingen door deze bronimport.

## Test en acceptatie

- Open https://test.kozijnthuis.nl en log in met het bestaande testaccount.
- Kies alle vier de producttypen; pas maat, indeling en kleur aan. De schets en oppervlakte veranderen.
- Controleer invoergrenzen, doorgaan naar de samenvatting, terug naar ontwerp, en lokale download (gebruik fictieve gegevens).
- Controleer mobiel menu, desktop, FAQ, privacy-pagina en herkenbaarheid van het logo.
- Zonder wachtwoord hoort de server HTTP 401 terug te geven.

Lokale browserproef: desktop (1440 px) en mobiel (390 px), alle assets, menu, maatvalidatie, SVG, aanvraagstap en gegenereerde downloadinhoud. Browserproef gebruikt inlined lokale assets vanwege de netwerkbeperkingen van de bouwomgeving; daadwerkelijke bestandsdownload en live testserver zijn nog niet geverifieerd. `tests/browser.py` voert de lokale proef uit met Python, BeautifulSoup, Playwright en Chromium.

## Grenzen

Geen prijsberekening, echte aanvraagverzending, contactgegevensverzameling, betaalfunctie, tracking, klantendossier of CompanyControl-koppeling. Geen verzonnen referenties, garanties, assortimentstoegankelijkheid of vestigingsadres. De producttypen/materialen zijn conceptkeuzes. Een definitieve privacyverklaring en bedrijfsgegevens vereisen nog vaststelling. De code heeft geen externe runtime-afhankelijkheden. Koppeling aan de bestaande Intake API v1 volgt als afzonderlijk werkpakket, met server-side secrets, gecontroleerde bronidentiteit, idempotentie, validatie en ontvangstbewijs. Geen tweede CRM.

## Configurator v1.1
Vaste vergelijkingsschaal voor alle toegestane maten en producttypen (1 m = 50 SVG-eenheden; geen fysieke schermmaat of productietekening). De detailstand past de tekening automatisch in beeld. Bewaar maximaal 30 verschillende ontwerpen met per ontwerp een aantal en optionele fictieve ruimte; wijzig of verwijder items en download één samenvatting met hoeveelheden en indicatieve oppervlakten. De lijst bestaat alleen in paginageheugen; herladen sluit de lokale aanvraag. Geen echte persoonsgegevens, foto-upload, serveropslag of CompanyControl-verzending. De zes-file deploymentinventaris en de VPS-gateway blijven ongewijzigd.

## Merkidentiteit
De vaste slogan van Kozijn Klaar is **Klik. Klak. Klaar.** (vastgesteld 14 december 2026). Gebruik deze in de hero, merkregel, footer en paginatitel. Het originele logo en de toekomstvisualisatie blijven ongewijzigd.

De slogan verwoordt de klantreis: **Klik** = het gewenste kozijn online aanklikken en samenstellen; **Klak** = het kozijn laten plaatsen na advies, maatcontrole en akkoord; **Klaar** = genieten van het afgeronde resultaat. Het is geen belofte van een specifiek kliksysteem, instant bestelling of gegarandeerde plaatsingsduur.

## Klikvoordeel v1.2 — voorstel, nog geen commerciële regeling
Vijf optionele voorbereidingsvragen (globale maten, foto's beschikbaar, gecombineerde plaatsing, flexibele planning, binnenruimte vrijmaken). De demonstratie rekent per ja 20 punten en 1 procentpunt voorbeeldkorting, maximaal 100 punten / 5%. Nee, onbekend en niet ingevuld tellen nul. Eerlijk antwoorden en overslaan blijven mogelijk; geen upload, toestemming voor marketing, persoonsgegevens, gevaarlijke voorbereidende werkzaamheden of definitieve meetverantwoordelijkheid. De demo-antwoorden, versie en score komen uitsluitend in de lokale download. Werkelijke kortingsregels, grondslag, kostenbesparing, maximumbedrag, combinatieregels, margebewaking en menselijke controle worden later in CompanyControl goedgekeurd; de browser is niet prijsautoritatief. Dit is geen kortingsbelofte. De bestaande zes-file testdeployment blijft ongewijzigd.

## Testuitrol via outbound pull
Website-CI verifieert uitsluitend de release. De VPS haalt goedgekeurde actuele develop-bronbestanden via HTTPS op en gebruikt lokaal dezelfde beperkte gateway. Zie [deploy/README.md](deploy/README.md). De timer vereist afzonderlijke eenmalige, hash-gepinde installatie; CI alleen bewijst geen publicatie.


## Scrollbusje — scrollgestuurde merkanimatie
Onderaan het scherm rijdt een compact zwart Kozijn Klaar-busje horizontaal mee met de verticale pagina-scroll. De positie wordt rechtstreeks uit de scrollvoortgang berekend: bovenaan links, onderaan rechts; er is geen zelfstandige timer of automatische loop. De animatie schaalt op mobiel, neemt geen muis-/touchbediening over en respecteert `prefers-reduced-motion` door het busje stil te laten staan. Het busje is een decoratief inline SVG-element; de bestaande zes-bestanden-release-inventaris blijft gelijk.
