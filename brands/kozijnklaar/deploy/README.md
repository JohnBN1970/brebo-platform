# Kozijn Klaar — aparte testuitrol

## Actuele route: VPS haalt goedgekeurde releases op

GitHub CI is verify-only: geen SSH, geen deploysecrets en geen servermutaties.
De eerdere SSH-push is vervangen vanwege herhaalde TCP-time-outs. De bestaande
root-owned gateway blijft ongewijzigd en wordt nu lokaal aangeroepen door het
eigen onbevoegde account `kozijnklaar_deploy`.

Elke tien minuten controleert de lokale systemd-timer via publieke HTTPS API
de exacte huidige `develop`-SHA. De meest recente website-CI en de afzonderlijke
deployment-separation workflow moeten beide geslaagd zijn voor dezelfde SHA,
branch, repository en vaste workflow-identiteit. Alleen push of een
handmatige website-dispatch op develop telt; geen PR/fork/main of oudere
groene run bij nieuwere mislukking. Bij een ongerelateerde develop-push zonder
website-CI blijft de bestaande website staan; een website-dispatch op actuele
develop kan deze SHA alsnog vrijgeven. Geen GitHub-token nodig.

De puller downloadt alleen de zes vaste statische bestanden en SHA256SUMS van
deze commit, weigert redirects, extra paden, afwijkende hashes en te grote
bestanden, en controleert vlak voor activatie opnieuw de branch-HEAD. De
bestaande gateway verifieert de bundel opnieuw, houdt zijn release-lock,
activeert atomair, vergelijkt echte lokale HTTP-bytes en controleert vóór en
na activatie HTTPS 401. Rollback blijft ongewijzigd.

## Eenmalige, bevoegde installatie op de VPS

1. Eerst reguliere PR-tests, merge naar develop en groen website- én
   deploymentscheidingsbewijs. Zet de oude GitHub-variabele
   KOZIJNKLAAR_TEST_DEPLOY_ENABLED op false om historische workflow-retries
   niet meer toe te staan. Geen andere GitHub- of VPS-instellingen veranderen.
2. Haal `deploy/install-pull-test.sh` op van de exacte beoordeelde Git-SHA;
   controleer de apart opgegeven SHA-256 van dat script vóór uitvoering.
   Gebruik nooit curl | bash of een ongepinde branch. Geef dezelfde exacte
   commit-SHA als enige parameter. De installer controleert de bestaande
   gatewayhash en eigenaar, account, groepsrechten, releasepad en HTTPS 401.
   Hij downloadt de puller met een ingebakken SHA-256-pin, installeert
   root-owned scripts en vaste systemd-units, verifieert de units en start
   timer en eerste run. Geen automatische scriptupgrades. Een afwijkend
   bestaand installatiebestand wordt niet overschreven.
3. Verwacht `KOZIJNKLAAR_TEST_DEPLOY_OK=<exacte actuele develop-SHA>`,
   `KOZIJNKLAAR_PULL_TIMER=ENABLED`. WAIT_WEBSITE_CI/WAIT_BOUNDARY_CI of
   HEAD_MOVED zijn geen bewijs van uitrol. Verifieer
   `readlink -f /srv/brebo/kozijnklaar/test/current` en de ingelogde website.
4. Controle/status: `systemctl list-timers kozijnklaar-pull-test.timer`,
   `journalctl -u kozijnklaar-pull-test.service -n 30 --no-pager`.
   Handmatige nieuwe controle: `systemctl start kozijnklaar-pull-test.service`.
   Stop bij incidenten met `systemctl disable --now kozijnklaar-pull-test.timer`
   en `systemctl stop kozijnklaar-pull-test.service`; bestaande release blijft.
5. Na bevestigde pull-uitrol kan de oude merkgebonden SSH-sleutel afzonderlijk
   worden ingetrokken. Niet automatisch tijdens deze installatie: andere
   SSH-gebruikers, firewall en sleutels blijven onaangetast. Verwijder dan
   uitsluitend de eerder vastgelegde forced-command key en eigen
   Environment-secrets; geen algemene SSH-wijzigingen.

## Grenzen

Uitsluitend test.kozijnthuis.nl, bestaande zes-bestanden-allowlist en bestaande
gateway. Geen DNS/Nginx/Office/PHP/database/productie, geen self-hosted runner,
geen willekeurige Git-checkout, geen uitvoering van uit GitHub opgehaalde
servercode door de timer. De publieke GitHub API heeft een beperkt requestbudget;
bij gewijzigde HEAD maximaal vier API-verzoeken per poll, bij gelijkblijvende
HEAD één. Bij rate limiting of netwerkstoring blijft de vorige release intact.
De beheerder moet installatie en echte browseracceptatie nog aantonen.
Historische SSH-inrichting `connect-test.sh` blijft uitsluitend als
historische bron bewaard; niet opnieuw activeren.
