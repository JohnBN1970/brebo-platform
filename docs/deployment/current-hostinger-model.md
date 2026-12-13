# Hostinger-deploymentmodel — scheiding test en productie

## Besluit en bewijs

Herstel #252, 13 december 2026. De oude workflow `website-deploy.yml` publiceerde elke develop-push rechtstreeks naar brebobv.nl, inclusief Drupal-wijzigingen en seedimport. De oude SEO-runtime en projectdiagnostiek gebruikten dezelfde productiesleutel. Deze vier workflows behouden hun historische commando's, maar zijn in de nieuwe bron onvoorwaardelijk geblokkeerd; ze hebben geen push- of workflow_run-trigger meer. Ook de publieke address-smoke is uitsluitend handmatig; de PDOK-broncontrole blijft automatisch.

Laatst aantoonbaar geslaagde productie-uitrol: [run 37781469361](https://github.com/JohnBN1970/brebo-platform/actions/runs/37781469361), 8 oktober 2026, `DEPLOYED_SHA=44121bb0944d0bc90115987b6500f641db8bc1a5`, homepage en projecten HTTP 200. Dit is historisch bewijs, **niet** een actuele uitlezing van de live server. De productiecheckout gebruikte `develop` onder `/home/u213420663/domains/brebobv.nl/public_html/platform`. De actuele server-SHA, lokale wijzigingen, databasestatus en rollbackbasis moeten vóór een latere release read-only worden geverifieerd. De herstelmerge zelf verandert geen productiecode of database.

## Ontwikkelstraat

```text
feature/fix -> PR -> CI/review -> develop
                                 |
                    afzonderlijke dev-platform gateway
                                 |
                     technische en functionele acceptatie
                                 |
                      geaccepteerde release naar main
                                 |
                     expliciete productie-releasevrijgave
```

- Develop is uitsluitend testbron. De nieuwe `dev-platform-deploy.yml` heeft een eigen GitHub Environment en SSH-identiteit, vaste host-key verificatie en exacte SHA. Automatische uitrol is standaard uit; handmatige dispatch standaard plan.
- De productie-SSH-jobs blijven vergrendeld totdat een afzonderlijke gecontroleerde productie-releaseprocedure is geïnstalleerd en geaccepteerd. Geen oude workflow heractiveren of gebruiken voor een release.
- Geen core/vendor-herstructurering, database-updates, module-installatie, config-import, seedimport of echte mail door deze herstelbatch. Dev-deployment doet uitsluitend fast-forward van de gecontroleerde checkout, cache rebuild en verificatie.
- Het deploymentcontract loopt op PR en push, zonder SSH of secrets.

## Provisioning dev-platform (beheerder, eerst verifiëren)

De werkelijke dev-host, serveraccount, database en opslagpaden zijn nog niet vastgesteld. De gateway ondersteunt bewust een apart niet-root account, buiten het bekende productieaccount, met eigen home onder /home en een exact geverifieerde host van de vorm dev-platform.<domein>. Een bestaande dev-installatie onder hetzelfde productieaccount voldoet niet; isoleer deze eerst. De namen hieronder zijn **fictieve voorbeelden**, geen vastgestelde serverinstellingen.

1. Maak of verifieer een afzonderlijke Drupal-testsite met eigen account, database/gebruiker (alleen rechten op testdatabase), publieke opslag en private opslag buiten alle documentroots onder /home/<testaccount>/private/. Gebruik uitsluitend fictieve of geschoonde testdata. Geen productie-API-sleutels, gedeelde schrijfrechten, productie-mailtransport of productie-Office-endpoint.
2. Gebruik een schone develop-checkout in de eigen public_html of public_html/platform. Bij de tweede structuur moeten de vijf publieke links (core, modules, profiles, sites, themes) naar deze checkout wijzen. Bewaar runtime-instellingen in genegeerde sites/default/settings.local.php (0600), geen secrets in Git.
3. Verifieer in settings.local.php de eigen database/gebruiker, publieke/private opslag en uitsluitend het exacte testhostpatroon, en zet pas daarna `$settings['brebo_dev_platform_deploy_guard'] = TRUE;`. Controleer SMTP-sink, test-Office en overige externe transports afzonderlijk. De attestaties zijn geen bewijs van netwerkisolatie.
4. Installeer de gereviewde `scripts/deployment/dev-platform-gateway.php` als `$HOME/.local/libexec/brebo-dev-platform-gateway.php`, buiten de checkout, zonder groeps-/wereldschrijfrecht. Configureer een **nieuwe** aparte SSH-key met forced command voor dit geïnstalleerde script, zonder interactieve shell, forwarding, PTY of agent-forwarding; bijvoorbeeld OpenSSH-opties `restrict,command="/usr/bin/php /home/<testaccount>/.local/libexec/brebo-dev-platform-gateway.php"` bij de nieuwe publieke key. Gebruik de op die server geverifieerde PHP-CLI. Niet de oude DEPLOY_SSH_KEY hergebruiken.
5. Maak `$HOME/.config/brebo/dev-platform-deploy.json` (eigenaar testaccount, 0600; map 0700) met uitsluitend de daadwerkelijk geverifieerde waarden.

```json
{
  "site_host": "dev-platform.example.invalid",
  "checkout": "/home/brebo_dev/domains/dev-platform.example.invalid/public_html/platform",
  "database": "brebo_dev_db",
  "database_user": "brebo_dev_user",
  "public_files": "/home/brebo_dev/domains/dev-platform.example.invalid/public_html/platform/sites/default/files",
  "private_files": "/home/brebo_dev/private/platform",
  "isolated_database_grants_verified": true,
  "test_transports_verified": true,
  "deploy_enabled": false
}
```

Zet beide verificatievelden alleen op true na echte beheercontrole. De gateway controleert actuele lokale Drupal settings vóór de eerste databaseverbinding, precies één testdatabaseverbinding, de host, paden, eigen opslag, origin en schone develop-branch. Een wijziging onder sites/ wordt geweigerd totdat deze apart is gereviewd en ingericht. Geen multisite, force-reset of automatische schemawijziging. Bij een afwijkende inrichting stopt de gateway; breid de toegestane contracten alleen via review uit.

## GitHub-omgeving en eerste proef

Maak Environment `dev-platform` met branchrestrictie develop. Stel de werkelijke `BREBO_DEV_SSH_HOST`, `BREBO_DEV_SSH_PORT`, `BREBO_DEV_SSH_USER`, `BREBO_DEV_SITE_HOST` in als variables en `BREBO_DEV_DEPLOY_SSH_KEY`, `BREBO_DEV_SSH_KNOWN_HOSTS` als aparte environment-secrets. Host-key onafhankelijk verifiëren; geen accept-new. De repository-variable `BREBO_DEV_DEPLOY_ENABLED` blijft afwezig of false totdat de handmatige planproef is geslaagd. Er is geen geheime inhoud nodig in de repository.

- Run workflow BREBO dev-platform deploy vanaf develop met mode plan. Verwacht `DEV_PLATFORM_PLAN_OK=<exacte SHA>`. Dit controleert configuratie, paden, lokale settings en actuele Git-tip; nog geen live database of HTTP-acceptatie en geen checkout-update.
- Pas na succesvolle planproef, controle van grants/testtransports, akkoord beheerder en back-up van de dev-omgeving: zet serverconfig deploy_enabled en repo-variable BREBO_DEV_DEPLOY_ENABLED expliciet op true. Run mode deploy. Verwacht `DEV_PLATFORM_DEPLOY_OK=<exacte SHA>`. Gateway vergrendelt, weigert verouderde SHA/non-fast-forward/gewijzigde siteconfig, controleert opnieuw de testdatabase, herbouwt cache, controleert HTTPS-homepage en vergelijkt publieke logo-bytes met de checkout.
- Bij Basic Auth of afwijkende webroot stopt de proef totdat een gecontroleerde testtoegang is ingericht. Nooit redirecten naar productie of testbeveiliging omzeilen.
- Registreer daarna ingelogde functionele acceptatie van Office-test + dev-platform. De code- en contracttest is geen live deploymentbewijs.
- Bij fout: zet beide deployflags uit; inspecteer checkout, vorige SHA en cache. Geen automatische destructieve rollback of schemawijziging. Herstel onder beheer van de geïsoleerde testaccount vanuit het vastgelegde vorige punt.

## Productierelease en historische risico's

**Productie blijft bevroren in de GitHub-uitrolroute.** De bestaande site blijft draaien. De oude productiecommands worden niet automatisch naar een nieuwe branch of tag omgebouwd; dat zou de nog niet geverifieerde productiecheckout en database raken.

- Controleer de daadwerkelijk actieve SHA/marker en schone working tree via bevoegd read-only serverbeheer. Leg dit vast als productiebaseline en reconcilieer met main; geen force-push, geen productie-reset naar develop.
- Verifieer dat er geen oude productie-deployment meer loopt of in de wachtrij staat. GitHub kan oude workflowdefinities opnieuw uitvoeren. Trek de oude brede DEPLOY_SSH_KEY en bijbehorende authorized_keys toegang in via bevoegd beheer (of beperk deze aantoonbaar); controleer alle oude refs en resterende triggers. De bronblokkade op develop is op zichzelf geen intrekking van historische toegang.
- Pas na gezamenlijke acceptatie: reguliere release-PR naar main en immutable release-tag met exacte SHA, goedgekeurde DB/bestandenback-up en rollbackpunt, aparte production Environment met verplichte reviewer en geen zelfgoedkeuring/bypass, aparte beperkt bevoegde productie-identiteit. Alleen expliciete release-dispatch, geen develop- of automatische productietrigger.
- Nieuwe productie-releasegateway eerst los reviewen en acceptatietesten. Oude SEO-/projecttaken alleen via de goedgekeurde release, nadat database-impact en rechten zijn beoordeeld. Geen release-activering in #252.

De PR voor de persoonlijke klantomgeving #251 kan na de herstelmerge opnieuw worden vergeleken met develop en via de herstelde integratiebranch worden getest. Nog geen openbare klanttoegang, mail of uploads activeren.
