# Kozijn Klaar — aparte testuitrol

Doel: na geslaagde website-CI op develop uitsluitend de statische webroot
van test.kozijnthuis.nl vervangen. Geen wijziging van DNS, Nginx, Office, PHP,
databases of productiedomeinen. Geen PR heeft deploycredentials. De workflow
staat standaard uit. De release-SHA is de geteste en op het moment van verzending
actuele develop-commit. GitHub serialiseert releases; een herhaling van dezelfde
SHA is idempotent. De gateway verifieert het manifest en de daadwerkelijke
lokale HTTP-bestanden; voor en na activatie moet HTTPS zonder login 401 geven.

## Eenmalige inrichting (bevoegde VPS-beheerder)

1. Controleer dat /srv/brebo/kozijnklaar/test/current een symlink naar een
   bestaande directe release onder /srv/brebo/kozijnklaar/test/releases is.
   Controleer eigenaar en rechten van alle bovenliggende directories. De
   bestaande loopback-listener 127.0.0.1:18084 met Host test.kozijnklaar.nl
   en HTTPS-afscherming test.kozijnthuis.nl blijven ongewijzigd.
2. Maak een afzonderlijk systeemaccount kozijnklaar_deploy met eigen groep,
   /bin/sh, vergrendeld wachtwoord, geen sudo en geen andere groepsrechten.
   Het home is /var/lib/kozijnklaar-deploy en blijft root-owned, niet schrijfbaar
   voor dit account. Geef alleen dit account schrijfrecht op test en
   test/releases (niet recursief; bestaande releases niet aanpassen).
   De ouder /srv/brebo/kozijnklaar moet voor het account niet schrijfbaar zijn.
   De Nginx-worker behoudt lees-/traverserechten.
3. Installeer uitsluitend een beoordeelde versie van deploy/gateway.py als
   root:root, modus 0755, op /usr/local/libexec/kozijnklaar-deploy.py.
   De deploygebruiker mag het bestand en alle bovenliggende directories niet
   wijzigen. Python 3.9+ en curl vereist. Maak de sleutel op een vertrouwde
   beheercomputer, uitsluitend voor dit doel. Zet de publieke sleutel in een
   root-owned authorized_keys-bestand voor dit account (home en .ssh ook
   root-owned). De enige geautoriseerde regel begint exact met:
   
       restrict,command="/usr/bin/python3 -I /usr/local/libexec/kozijnklaar-deploy.py" ssh-ed25519 ...

   Controleer effectieve sshd-configuratie voor het account en bestaande
   AuthorizedKeysCommand, AuthorizedKeysFile, trusted user CA en overige
   authenticatiebronnen; geen alternatieve onbeperkte authenticatie toestaan.
   Geen publieke key of wachtwoord hergebruiken van Office of productie.
   De gateway weigert een shell, andere opdrachten, verkeerde gebruiker of
   ongeldige commit. Laat het account niet in een algemene deploygroep toe.
4. Maak GitHub Environment kozijnklaar-test, uitsluitend develop toegestaan.
   Voeg twee environment secrets toe: KOZIJNKLAAR_TEST_DEPLOY_KEY (de eigen
   private deploysleutel) en KOZIJNKLAAR_TEST_KNOWN_HOSTS (hostkeyregel op
   basis van de op de VPS lokaal geverifieerde publieke SSH-hostsleutel,
   met test.kozijnthuis.nl of [test.kozijnthuis.nl]:PORT als hostveld).
   Geen sleutel of authenticatiedata in Git, issues, chat of workflowlogs.
   Stel repository variable KOZIJNKLAAR_TEST_SSH_PORT alleen in als de poort
   afwijkt van 22.
5. Test met de eigen sleutel dat een losse SSH-shell/andere opdracht geweigerd
   wordt, en verifieer HTTPS 401, bestaande testpagina en huidige release.
   Zet pas daarna repository variable KOZIJNKLAAR_TEST_DEPLOY_ENABLED op true.
   Start de Kozijn Klaar website CI op develop via Run workflow als die
   beschikbaar is, of via de volgende geteste develop-push voor dit merk.
   Het deploymentjob wordt alleen na succesvolle verify uitgevoerd.
6. Verwachte marker: KOZIJNKLAAR_TEST_DEPLOY_OK=<exacte commit-SHA>.
   Controleer de testpagina ingelogd, assets en configurator op desktop/mobiel.
   Dit is afzonderlijke functionele acceptatie, geen productievrijgave.
   Bij een blokkade blijven bestaande releases behouden. Zet de repository
   variable terug op false bij incidenten. Revoke de eigen deploysleutel
   indien nodig; andere deployments blijven ongemoeid.

## Grenzen

Een automatische release is statisch, heeft exact zes publieke bestanden en
een SHA256SUMS. De gateway accepteert geen paden buiten deze inventaris,
symlinks, uitvoerbare servercode, databases, secrets of remote shellopdrachten.
Een gewijzigde inventaris of server-side intake vraagt een nieuwe beoordeling
van het gatewaycontract; de bestaande Office Intake API blijft de bronroute.
De eerdere root-installatiefallback mag niet via GitHub CI worden uitgevoerd.
Actuele serverinrichting en sleutelbeheer zijn nog niet geverifieerd door deze PR.
