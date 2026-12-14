# Changelog

Tous les changements notables de ce projet seront documentés dans ce fichier.

Le format est basé sur [Keep a Changelog](https://keepachangelog.com/fr/1.0.0/),
et ce projet adhère au [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Non publié] - campagne de l'audit du 2026-12-04

Détail par item dans l'historique git (trailers `Todo: T-NNN`) ; items restants dans `todo.md`.

### Sécurité
- IP du visiteur non falsifiable (proxies de confiance), permissions sur les routes d'administration
  des boîtes, filtres et anti-spam, rôle super-admin réservé, OAuth avec état, reCAPTCHA obligatoire
  quand configuré, limites par adresse normalisée, sessions « mes tests » bornées et régénérées,
  annulation réservée au créateur, analyse BIMI sans requête vers un réseau privé, journaux sans mot
  de passe IMAP ni code de vérification.

### RGPD
- Résultats supprimés avec leur test, purge des vérifications, appareils et limites expirés,
  commande `gdpr:erase {email}`, table `marketing_consents` et lien de désinscription signé (HubSpot
  mis à jour), adresses retirées des journaux et des alertes Slack.
- Consentements marketing conservés 3 ans après leur dernière activité, retirés compris ; au-delà,
  supprimés et, s'ils étaient actifs, retirés dans HubSpot. Pas de double opt-in pour l'instant ;
  après un `gdpr:erase`, une personne qui refait un test peut consentir de nouveau (décisions du
  2026-12-04).

### Résultats
- Onglets Gmail (Promotions, Mises à jour, Forums, Réseaux sociaux) comptés en boîte de réception
  partout ; boîte injoignable exclue du calcul et signalée ; Outlook et Yahoo lisent les messages
  récents ; une session par boîte pour tous les tests en attente ; SPF sur le Return-Path, DMARC et
  BIMI sur le From ; règles de filtrage IP (CIDR), domaine (frontière de point) et MX appliquées ;
  IP d'envoi, DNS inverse et filtres anti-spam enregistrés. Le bonus DNS inverse de la note (jusqu'à
  +1,5) ne s'applique qu'aux tests reçus après ce changement : leurs notes ne se comparent pas
  exactement à celles des tests plus anciens.

### Rotation d'adresses (T-067)
- Quota quotidien par domaine professionnel du testeur (`RATE_LIMIT_PER_DOMAIN`, 20 : le 21e test du
  jour d'un même domaine est refusé), webmails et tenants partagés exemptés ; refus traduit, sans
  inviter à changer d'adresse ; la page « mes tests » affiche le quota le plus serré et dit lequel.
  Refus journalisé avec le seul domaine (`[TEST_CREATE] Daily test quota reached`), jamais l'adresse
  ni l'IP.
- Refus de quota traduits (adresse, IP, domaine) ; `POST /test` répond dans la langue du formulaire
  (champ `lang`).
- Langue du test : `tests.language` suit désormais la langue de la page (avant : toujours `en`) ; le
  propriétaire HubSpot d'une nouvelle fiche suit cette langue (`fr` vers `HUBSPOT_LEAD_OWNER_FR`, sinon
  `HUBSPOT_LEAD_OWNER_EN`).
- Une fiche HubSpot par domaine professionnel : l'alerte d'un testeur sans fiche, dont un collègue
  du domaine en a une, met à jour la fiche de ce collègue avec les seuls chiffres du test (taux,
  score, domaine d'envoi, date, compteur d'alertes rattachées) et n'en crée plus de nouvelle, donc ne
  relance aucun workflow de création ; jamais ses liens, sa langue, son consentement, son adresse.
  Webmails : une fiche par adresse, comme avant. Toute la synchro est sous verrou (90 s) : par domaine
  professionnel, par adresse pour un webmail ou sans Public Suffix List ; sans elle, aucun
  regroupement. Note Slack « HubSpot: added to the existing contact for <domaine>, owned by
  <propriétaire> ». La fiche n'est retrouvée que tant qu'un test du domaine reste en base (rétention).
  Détail : `docs/HUBSPOT.md`.
- `gdpr:erase` liste à part la fiche de domaine d'un collègue, avec la consigne de ne pas la
  supprimer ; quand l'adresse effacée a sa propre fiche, les tests des collègues qui y sont
  rattachés en sont détachés, y compris d'une fiche que seule la recherche HubSpot retrouve, sous le
  verrou HubSpot des alertes, celui du domaine ou, à défaut, celui de l'adresse (pris par une
  alerte : la commande s'arrête sans rien effacer, à relancer). Une alerte de l'adresse en cours
  pendant l'effacement s'arrête dès qu'elle voit son test effacé (à la réservation, sous ce verrou
  avant d'écrire dans HubSpot, puis juste avant le message Slack ; issue `erased`) : ni fiche
  HubSpot recréée, ni message Slack ; un effacement validé après ce dernier contrôle laisse partir
  le message, jusqu'à 10 s après la fin de la commande, et l'étape Slack à la main de `gdpr:erase`
  le couvre : elle donne à chercher les identifiants `MS-…` des tests effacés et l'adresse masquée
  que montrent les alertes (qui retrouve aussi celles des tests déjà purgés, et celles d'autres
  testeurs de même initiale). N'en sont à effacer que les alertes d'un test listé ou relevé dans
  l'historique de `mailsoar_test_report_url` de la fiche à effacer (la ligne de la fiche dit de le
  relever avant de l'effacer), et celles dont le bouton HubSpot mène à cette fiche sans la note
  « added to the existing contact for » (un collègue rattaché) ; le domaine d'envoi, listé, n'est
  qu'un indice ; les autres restent dans Slack (décision du 2026-12-14). La ligne est échappée
  (domaine d'envoi venu d'une signature DKIM). Un comptage des tests de collègues en échec est
  affiché « inconnu ». Une erreur de base de données n'est rapportée que par son code SQLSTATE, sans
  l'adresse que porterait son message ; après la validation de l'effacement, la fiche de domaine est
  listée quand même et la commande dit de relancer.
- Alerte spam : durée maximale du job portée à 90 s ; au dernier essai, ou lancée à la main par
  `alerts:spam`, un verrou HubSpot encore occupé ne retient plus l'alerte (note de saisie
  manuelle). Fiche HubSpot écrite mais id non enregistré sur le test (erreur de base) : la fiche
  est annoncée, plus de note de saisie manuelle qui la doublerait. L'échec de synchro HubSpot est
  journalisé sans le message de l'exception (classe et statut HTTP seuls) : celui d'un échec de
  connexion portait l'adresse du testeur ; la recherche d'une
  fiche par adresse relance tout échec de transport (connexion, connexion coupée, certificat…) sans ce
  message, avec le seul numéro d'erreur cURL, pour le journal du worker (retrait de consentement
  compris). Le domaine d'envoi est échappé dans le texte de notification Slack. À la reprise d'une
  alerte déjà synchronisée sur la fiche du testeur, la note Slack dit « contact already synced on a
  previous attempt » au lieu de « existing contact updated » ; sur la fiche d'un collègue rattaché,
  elle redit la note de rattachement, même si le domaine est devenu un webmail entre-temps, en
  nommant le domaine de rattachement (ou, si l'adresse n'est plus sur un domaine professionnel, son
  domaine enregistrable ; « its domain » sans Public Suffix List).
- Démon `emails:watch` : limite de chaque worker portée de 180 à 300 s (120 s de file, le plus long
  job, une lecture IMAP bloquée de 30 s et une marge) ; à 180 s, un worker pouvait être tué en plein
  job.
- Migrations : `verification_rate_limits.type` en `varchar(20)` ; domaines de webmails ajoutés aux
  lignes de leur fournisseur (hotmail.fr, yahoo.co.uk…) ; colonne `tests.hubspot_domain_contact_id`.

### Supprimé
- Route `POST /test/check-limits` : publique, sans appelant ; le quota est contrôlé par `POST /test`.

### Exploitation
- Seed des fournisseurs, systèmes anti-spam et règles à partir des données de production ; tâches de
  relevé et de réparation des boîtes limitées à la production ; files de secours du démon ; valeurs
  de production de `config/services.php` prises par défaut en production seulement ; suite de tests
  verte, garde contre une configuration en cache.
- Boîtes désactivées par la vérification des connexions retestées chaque matin
  (`email:retest-disabled`) : réactivées si elles répondent, abandonnées après 7 retests ratés
  d'affilée ou si elles restent instables, annoncées sur Slack. « Try again later » compte comme une limitation passagère, qui ne désactive plus.

## [1.1.1] - 2025-01-06

### Supprimé
- 🧹 **Nettoyage du projet** : Suppression de 40+ fichiers non utilisés
  - 15 fichiers PHP de test/debug à la racine
  - 1 script bash de test (`check_cron_remote.sh`)
  - 2 fichiers SQL temporaires
  - 3 seeders non utilisés (CompleteSetupSeeder, InitialSetupSeeder, ProductionDataSeeder)
  - 4 vues blade obsolètes
  - 1 fichier public non utilisé (`outlook-oauth-guide.php`)
  - 5 modèles archivés dans `app/Models/Archive/`
  - 2 modèles non utilisés (UserPreference, EmailFolderMapping)
  - 1 contrôleur non utilisé (TestLaPosteController)
  - 8 commandes Console non utilisées (debug et repair commands)

### Technique
- Projet nettoyé pour le versioning et la production
- Conservation uniquement des seeders essentiels pour le hard reboot de la base de données

## [1.1.0] - 2025-01-06

### Ajouté
- 📅 **Intégration Calendly** : Call to action pour réserver des consultations d'experts
  - CTA principal dans la page de résultats après les statistiques
  - Bouton flottant "Talk to an expert" à côté de "My Tests"
  - Préremplissage intelligent du formulaire Calendly avec :
    - Email du créateur du test
    - Lien direct vers les résultats
  - Support multilingue (FR/EN) pour tous les textes du CTA

- 💬 **Boutons flottants améliorés** :
  - Conteneur unifié pour l'alignement parfait
  - Style cohérent entre les boutons
  - Responsive sur mobile (empilage vertical)
  - Animation d'apparition au chargement

### Modifié
- Refactorisation du layout `app.blade.php` pour un conteneur de boutons flottants unifié
- Mise à jour des fichiers de traduction (FR/EN) avec les nouvelles clés pour le CTA

### Technique
- URL Calendly : `https://calendly.com/pierre-mailsoar/talk-expert-test-deliverability`
- Fixes CSS pour éliminer les barres de scroll horizontales dans la popup Calendly
- Z-index optimisés pour la superposition correcte des éléments

## [1.0.0] - 2025-01-01

### Initial Release
- 🎯 Système de test de placement d'emails complet
- 📊 Analyse SPF/DKIM/DMARC
- 🌍 Interface multilingue FR/EN
- 📈 Dashboard administrateur
- 🔒 Sécurité avec rate limiting et vérification par email
- 📧 Support multi-providers (Gmail, Outlook, Yahoo, etc.)
- 🗄️ Système d'archivage automatique