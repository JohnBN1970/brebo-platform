# Ontwikkelworkflow BREBO Platform

## 1. Intake

Nieuwe voorstellen starten in de Ideeënbus. Tijdens triage wordt bepaald of het voorstel wordt:

- afgewezen of uitgesteld;
- direct omgezet naar een afgebakend Issue;
- eerst uitgewerkt als RFC;
- vastgelegd als ADR of formeel besluit;
- gekoppeld aan een release of milestone.

## 2. Branchstrategie

```text
main
└── develop
    ├── feature/*
    ├── fix/*
    └── docs/*

main
└── hotfix/*
```

### `main`

Bevat alleen geaccepteerde releases en urgente productiecorrecties.

### `develop`

Is de integratiebranch voor Platform 1.0 en de bron voor dev-platform.

### Feature- en fix-branches

Starten vanaf de actuele `develop` en keren via een Pull Request terug naar `develop`.

### Hotfixes

Starten vanaf `main`, worden getest en daarna zowel naar `main` als terug naar `develop` verwerkt.

## 3. Stacked Pull Requests

Gestapelde PR's zijn alleen toegestaan wanneer:

- de afhankelijkheid technisch noodzakelijk is;
- iedere PR de juiste base branch gebruikt;
- de keten zichtbaar in de PR-beschrijving staat;
- iedere PR één afzonderlijk doel houdt;
- na merge van een voorganger de volgende PR opnieuw op de correcte base wordt gecontroleerd.

Voor gewone wijzigingen hebben onafhankelijke PR's de voorkeur.

## 4. Review

Review controleert minimaal:

- scope en gekoppeld Issue;
- modulegrenzen en architectuur;
- configuratie- en data-impact;
- security en secrets;
- cacheability en toegangscontrole;
- testresultaten;
- deployment- en rollbackstappen;
- documentatie.

## 5. Merge

Gebruik bij voorkeur squash merge voor afgebakende feature- en fix-PR's, zodat `develop` een leesbare geschiedenis houdt. Een merge commit kan worden gebruikt wanneer een bewuste branchgeschiedenis behouden moet blijven.

## 6. Deployment naar dev-platform

Herstel #252: develop is uitsluitend de integratie- en testbranch. De oude productie-deploy, SEO-runtime en projectdiagnostiek zijn onvoorwaardelijk geblokkeerd. De nieuwe afzonderlijke dev-platform workflow gebruikt uitsluitend de geverifieerde testgateway; automatische uitrol staat standaard uit. Zie [het deploymentmodel](../deployment/current-hostinger-model.md) voor provisioning, scheiding van accounts/database/opslag, plan/deploy en rollback. Verander geen productie-instellingen of credentials vanuit een ontwikkel-PR.

## 7. Acceptatie en release

Na merge naar develop:

1. deploy uitsluitend naar dev-platform, na afzonderlijke inrichting en planproef;
2. technische controles en gezamenlijke Office-test/Platform-praktijkacceptatie uitvoeren;
3. acceptatie en exacte SHA registreren;
4. gebreken als aparte issues verwerken;
5. geaccepteerde wijzigingen regulier bundelen in een release naar main;
6. release notes, immutable release-tag, back-up en rollbackbewijs vastleggen;
7. productie uitsluitend na expliciete goedkeuring via een afzonderlijke beveiligde releaseprocedure. Totdat die procedure en de bestaande productiebaseline werkelijk geverifieerd zijn, blijven de historische productie-workflows uit.

Geen automatische publicatie naar brebobv.nl bij een develop-merge. De GitHub-bronpoort bewaakt deze scheiding. Een groene CI is geen bewijs van actieve testuitrol of productieacceptatie.
