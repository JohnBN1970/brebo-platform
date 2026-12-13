# Persoonlijke aanvraagomgeving — dev-platform

Aanleiding: [Platform #250](https://github.com/JohnBN1970/brebo-platform/issues/250) en [Office #2477](https://github.com/JohnBN1970/brebo-office/issues/2477). Office is eigenaar van vragen, uitnodigingen, revisies en ingediende voorstellen. Platform is uitsluitend de klantpresentatie en de e-mailverificatie. Geen tweede CRM, geen automatische verwerking naar een Deal.

## Testcontract

- `/aanvraag/aanvullen` is standaard uitgeschakeld. Alleen exact ingestelde HTTPS-host met naamvorm `dev-platform.*`, zonder querystring. Geen productie- of directe browser-to-Office-koppeling.
- Uitnodigingsgeheim in URL-fragment; de pagina verwijdert dit via history.replaceState en stuurt het uitsluitend met de formulier-POST. Bij uitgeschakelde JavaScript kan de uitnodigingscode handmatig worden ingevuld.
- Vooraf gecontroleerde uitnodiging/contactbinding via de afzonderlijke, ondertekende Office-test-gateway. Alleen het expliciet vrijgegeven fictieve testadres krijgt een achtcijferige code. Tien minuten geldigheid, maximaal vijf pogingen, Drupal Flood per IP/uitnodiging/e-mailadres. De code wordt met HMAC en willekeurige salt gecontroleerd; geen plaintext code in sessie. De tijdelijk benodigde uitnodiging en de daarna verkregen Office-sessie blijven uitsluitend server-side in Drupal-sessiedata. Geen token in HTML na verificatie, geen logging van transportbody's, geen third-party scripts. CSRF, same-origin signalen, no-store/noindex/no-referrer en nonce-CSP. Sessienummer vernieuwen na mailboxbewijs.
- Ondertekende requests naar exact `https://office-test.brebobv.nl/office-test/api/customer-intake/v1/request`: aparte doelgebonden secret, verse nonce, maximaal 64 KiB, TLS-verificatie, geen redirects, cookies of querysecret. Office weigert gewijzigde Deal-/intake-revisie en ingetrokken/verlopen uitnodigingen.
- Vragen, antwoorden en revisie uit Office. Opslaan, hervatten in dezelfde browsersessie, extra duurzaamheidsvragen eerst tonen, daarna indienen. Na afsluiten/verlies van sessie kan een nieuwe uitnodiging nodig zijn. De klant kan niet zelf een Deal-ID kiezen, geen kredietgegevens lezen of bestandsreferenties schrijven. Office-medewerker beoordeelt de ontvangen antwoorden. Documentuploads zijn in deze versie expliciet niet beschikbaar.

## Configuratie en uitrol

Geen secrets, adres of runtime-instellingen in Git. Pas na gecombineerde Office-/Platform-review, schema-installatie en testvrijgave op dev-platform configureren:

- `brebo_deal_customer_portal_test_host`: de daadwerkelijk vastgestelde testhost, zonder schema of poort.
- `brebo_deal_customer_portal_secret`: eigen willekeurig geheim van minimaal 32 bytes, exact gelijk aan het afzonderlijk ingestelde Office-test-doelgeheim. Niet de algemene Office/Platform shared secret.
- `brebo_deal_customer_portal_test_recipient`: specifiek vrijgegeven testmailboxadres, overeenkomend met de Office-testcontactpersoon.
- `brebo_deal_customer_portal_enabled` en `brebo_deal_customer_portal_mail_enabled`: uitsluitend expliciete boolean TRUE op dev-platform; standaard FALSE. Mail pas activeren als testtransport en ontvanger gecontroleerd zijn.

Normale dev-platform deploy (zie docs/development/workflow.md), bestaande module behouden, `vendor/bin/drush cache:rebuild` na routewijziging. Geen module-installatie, nieuwe Drupal-databasetabel of config-import nodig. Controleer werkelijke HTTPS Secure/HttpOnly/SameSite-sessiecookie, upstream requestlimiet, flood-opslag, geen requestbody-logging en no-cache-headers op de echte server. Geen productie. Rollback: flags FALSE, code terug naar vorige geteste release, cache rebuild, Office-uitnodiging intrekken.

## Tests

Bestaande workflow BREBO Contact and privacy voert `vendor/bin/phpunit -c core --colors=never modules/custom/brebo_contact/tests/src/Unit` uit. Nieuwe unitproef gebruikt Guzzle MockHandler, Symfony-testsessie en gemockte mail/flood: geen echte Office-request of mail. Controleer daarnaast na expliciete vrijgave met één fictieve Deal en testmailbox: verzenden, link openen, juiste/verkeerde code, vernieuwde browsersessie, opslaan/hervatten, vervolgvragen, dubbele indiening, medewerkerbeoordeling, verlopen/ingetrokken link en gewijzigde scope, mobiel/keyboard. Unitproef is geen bewijs van live transport of gebruikersacceptatie.
