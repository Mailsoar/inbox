# HubSpot : synchronisation des leads

Ce que l'application écrit dans HubSpot, quand, et sur quelle fiche. Code :
`app/Services/SpamAlertService.php` (`syncHubSpot`) et `app/Services/HubSpotLeadService.php`.

## Quand

Uniquement quand un test terminé déclenche l'alerte spam (taux de spam au-dessus du seuil de
`mailsoar.spam_alert`), depuis `SendSpamAlertJob` (file `alerts`, 3 essais). Un test sans alerte
n'écrit rien dans HubSpot. La base légale est l'intérêt légitime ; le consentement marketing, lu dans
`marketing_consents`, n'est transmis que pour la fiche du testeur lui-même. La synchro a lieu une
seule fois par test : l'id de la fiche est gardé sur le test (`hubspot_contact_id` ou
`hubspot_domain_contact_id`), et un nouvel essai du job ne rappelle pas HubSpot.

Un échec HubSpot n'empêche jamais l'alerte Slack : elle part avec « HubSpot sync failed: add the lead
manually ».

## Quelle fiche (T-067)

Une fiche par **domaine professionnel**, une par adresse pour un **webmail**. Le domaine
professionnel est celui de l'adresse du testeur, ramené au domaine enregistrable
(`EmailHelper::businessDomain`) : `bob@mail.acme.com` et `Alice@ACME.com` donnent `acme.com`. Les
webmails et les tenants partagés (lignes b2c de `email_providers`, `mailsoar.free_email_domains`,
`FREE_EMAIL_DOMAINS`) n'ont pas de domaine professionnel. Ce n'est pas le domaine d'envoi du test.

Pour un testeur alerté, dans cet ordre :

1. **Il a sa fiche** (recherche par adresse dans HubSpot) : elle est mise à jour en entier, comme
   avant T-067. L'id va dans `tests.hubspot_contact_id`.
2. **Sinon, un collègue du domaine a une fiche connue** (`Test::hubspotContactIdForDomain` : un test
   encore en base, du même domaine professionnel, qui porte un id de fiche) : seuls les chiffres du
   test y sont écrits (voir plus bas). L'id va dans `tests.hubspot_domain_contact_id`. Aucune fiche
   n'est créée, donc aucun workflow HubSpot déclenché par la création d'un contact ne repart. Si
   cette fiche n'existe plus dans HubSpot (404), on passe au point 3.
3. **Sinon**, une fiche est créée pour le testeur (`tests.hubspot_contact_id`).

Les points 2 et 3 se font sous un verrou par domaine (`Cache::lock`, 60 s, attente 3 s) : deux
collègues alertés en même temps ne créent pas deux fiches. Verrou occupé : le job est retenté plus
tard ; au dernier essai, l'alerte part avec la note de saisie manuelle.

**Sans Public Suffix List** (`storage/app/psl/public_suffix_list.dat`, absente en dev au
2026-12-14, T-077), aucun regroupement : chaque adresse garde sa fiche. Le repli à libellés
réunirait des organisations sans rapport (tous les `*.gouv.fr`).

**Limite : la rétention des tests.** La fiche du domaine n'est retrouvée qu'à travers les tests
encore en base (`mailsoar.test_retention_days`, `TEST_RETENTION_DAYS` : 90 jours en production, 7 en
dev au 2026-12-14). Un domaine qui revient après la purge de tous ses tests obtient une nouvelle
fiche.

## Propriétés écrites

| Propriété | Fiche du testeur | Fiche du domaine (collègue) |
|---|---|---|
| `mailsoar_test_spam_rate`, `mailsoar_test_score`, `mailsoar_test_sending_domain` | dernier test en alerte | dernier test en alerte |
| `mailsoar_test_alerted_at` | date de la dernière alerte | date de la dernière alerte |
| `mailsoar_test_alert_count` | +1 | +1 |
| `mailsoar_test_report_url`, `mailsoar_test_admin_url`, `mailsoar_test_language` | oui | jamais |
| `source`, `lead_source__drilldown_contact_level`, `hubspot_owner_id`, `hs_lead_status`, `hs_language` | si vides | jamais |
| `lifecyclestage` (`lead`, sans jamais reculer), `mailsoar_test_user` | oui | jamais |
| `mailsoar_marketing_consent`, `mailsoar_marketing_consent_at`, base légale | depuis `marketing_consents` | jamais |
| `email` | à la création | jamais |

Sur la fiche du domaine, `mailsoar_test_alert_count` et `mailsoar_test_alerted_at` comptent donc les
alertes **de toutes les adresses rattachées à la fiche**, pas celles de la seule personne de la fiche.
L'adresse du collègue n'est écrite nulle part dans HubSpot, ni dans Slack, ni dans les journaux
(seuls l'identifiant du test, le domaine et l'id de fiche y paraissent). La note Slack dit
« HubSpot: added to the existing contact for acme.com ».

Le propriétaire d'une fiche créée suit la langue du test (`services.hubspot.lead_owners` : `fr` ou
`en`) ; depuis 2c0b6c6 cette langue est celle de la page du formulaire.

## Effacement (`gdpr:erase`)

La commande liste la fiche propre de l'adresse comme « Fiche HubSpot à effacer à la main ». Une fiche
de domaine (`hubspot_domain_contact_id`) est celle d'un autre testeur : elle est listée à part, avec
la consigne de ne pas la supprimer ; seuls les chiffres des tests de l'adresse effacée y ont été
écrits.

## À faire côté HubSpot

- **Libellés** : `mailsoar_test_alert_count` et `mailsoar_test_alerted_at` doivent dire « alertes
  rattachées à cette fiche » (toutes adresses du domaine), pas « alertes de ce contact ».
- **Collecte des formulaires** : le script HubSpot chargé par GTM collecte le formulaire de test
  (`#test-form`) et crée un contact à chaque envoi, hors de ce code. Tant que cette collecte reste
  active, le regroupement par domaine ne vaut que pour les fiches créées par l'application. L'équipe la
  coupe dans HubSpot avant le déploiement de T-067.
