# TODO — chantiers ouverts

> Prochain ID : T-078

Fichier unique des items ouverts qui survivent à une session. Règles reprises d'AEDA le 2026-12-04.

## Comment ce fichier reste honnête

0. **Chaque item a un ID stable `T-NNN`, jamais réutilisé**, dans son titre :
   `## T-042 [BLOQUANT|NORMAL][couche] titre`. `BLOQUANT` = faux aujourd'hui (donnée fausse, perte,
   faille ou panne possible) ; `NORMAL` = tout le reste (dette, doc, tests manquants). L'en-tête
   `Prochain ID` dépasse toujours le plus grand ID utilisé. Le code cite l'ID (`TODO(T-042)`), jamais
   un numéro de ligne. Un item planifié porte, sur une ligne à elle, le lien `→ plans/T-042-slug.md`.
   Contrôle : `node scripts/todo-ids.mjs --check` ; un titre sans ID reçoit le suivant avec `--assign`.
1. **Un item terminé est SUPPRIMÉ, pas coché**, dans le commit qui le termine (trailer
   `Todo: T-NNN`). Ce qui est fait vit dans git, pas ici.
2. **Aucune date relative.** Une date absolue, toujours, au format `AAAA-MM-JJ`.
3. **Chaque item porte une commande qui prouve qu'il est encore ouvert** (puce « Verifier » avec une
   commande entre backticks, ou `manuel :` pour une décision ou une mesure faite à la main). Si la
   commande ne dit plus ce que l'item affirme, il y a trois possibilités, à examiner dans cet ordre :
   la commande est fausse ; l'item est mal écrit ; le défaut est corrigé (alors seulement, supprimer).
   Une commande doit pouvoir lire « fermé » : demandez-vous ce qu'elle rendrait une fois le défaut
   corrigé — si c'est la même chose, elle ne prouve rien.
4. **La provenance est écrite** : « vérifié le X » et « rapporté par la revue Y, non revérifié » ne
   valent pas la même chose.

Rien n'est reporté « à plus tard » hors de ce fichier : ce qui est trouvé y entre comme item.

## T-049 [NORMAL][perf] Index unique de user_preferences.email sensible à la casse

Migration écrite (`2026_12_04_190000_make_user_preferences_email_unique_case_insensitive`) : index
unique `LOWER(email)` à la place de l'index sur `email` brut. Production vérifiée le 2026-12-04 en
lecture seule : 5 lignes, aucun doublon, aucune casse mixte ; dev : aucun doublon. Reste : la lancer
sur `inbox` (accord de l'utilisateur requis), puis en production au déploiement.

- Verifier : `php artisan migrate:status | grep 2026_12_04_190000` affiche « Ran »

## T-061 [NORMAL][ops] Application Microsoft (Azure) introuvable : OAuth Outlook impossible à reconfigurer

Constaté le 2026-12-04 : l'utilisateur n'a plus accès au compte Azure qui porte l'application OAuth
Microsoft (ou ne le retrouve pas). Sur inbox-dev, aucune application n'est configurée
(`MICROSOFT_CLIENT_ID` absent du `.env`) : la connexion OAuth d'une boîte Outlook y est impossible, et
on ne peut pas y ajouter l'URL `https://inbox-dev.myaeda.com/oauth/microsoft/callback`. Non vérifié en
production : les jetons déjà émis continuent de se rafraîchir sans URL de redirection, mais toute
nouvelle connexion, ou toute rotation du secret client, en dépend. À faire : retrouver le compte ou
créer une nouvelle inscription d'application (Entra ID, multi-tenant, IMAP.AccessAsUser.All +
offline_access) et renseigner `MICROSOFT_CLIENT_ID`, `MICROSOFT_CLIENT_SECRET`, `MICROSOFT_TENANT_ID`.
- Verifier : `grep -c '^MICROSOFT_CLIENT_ID=.' /home/forge/inbox-dev.myaeda.com/.env` (0 = ouvert)


## T-067 [BLOQUANT][metier] Rotation d'adresses : quota par domaine du testeur, une fiche HubSpot par domaine professionnel

Mesuré en production le 2026-12-14 (lecture seule) : euploading.com a créé 80 tests avec 71 adresses du
9 au 11/12 (1 à 2 IP par jour, 20 tests par IP), soit 71 fiches HubSpot sur les 79 premières synchros de
la période ; bitgate.com, 34 adresses les 29 et 30/11. Le quota par adresse ne voit rien, il n'existe
aucun quota par domaine, et chaque nouvelle adresse crée une fiche HubSpot (le workflow commercial
s'inscrit à la création). À faire : 20 tests par jour par domaine enregistrable (webmails exemptés), et
une seule fiche HubSpot par domaine professionnel.
→ plans/T-067-rotation-adresses-domaine.md
- Verifier : `grep -c "test_domain" app/Models/VerificationRateLimit.php` (0 = ouvert)

## T-068 [BLOQUANT][rgpd] Consentement non vérifié envoyé à HubSpot comme « Freely given consent »

Un premier consentement est enregistré sans vérifier à qui appartient l'adresse
(`MarketingConsent.php:58-61`), puis poussé à HubSpot avec `hs_legal_basis = Freely given consent`
(`HubSpotLeadService.php:144-158`). Rapporté par feature-challenger et gdpr-compliance-reviewer le
2026-12-14, confirmé dans le code : euploading.com a ainsi fait passer 70 consentements scriptés (9-11/12).
Comprend le nettoyage de ces consentements dans HubSpot et dans `marketing_consents` (décision de
l'utilisateur : retrait ou suppression).
- Verifier : `grep -c "verified_owner" app/Services/HubSpotLeadService.php` (0 = ouvert) ; manuel : nettoyage des consentements euploading.com fait

## T-069 [BLOQUANT][securite] Clés reCAPTCHA absentes en production, sans aucun signal

Vérifié le 2026-12-10 dans la config en cache de production : ni clé de site ni secret, donc
`recaptchaRequired()` renvoie false et le formulaire public n'a aucun contrôle anti-robot, sans le
moindre journal (`TestController.php:891-902`). À faire avant le déploiement de T-067 : poser les clés
(puis `config:cache` en production) et rendre leur absence visible en production (journal d'erreur ou
contrôle de santé).
- Verifier : manuel : en production, `php artisan tinker --execute 'var_dump((bool) config("services.recaptcha.secret"));'` affiche false (= ouvert)

## T-070 [NORMAL][alertes] Fils Slack groupés sur un domaine d'envoi partagé par un routeur

`openThreadFor` regroupe les alertes sur `sending_domain` pendant 7 jours (`SpamAlertService.php:187-197`).
Mesuré en production le 2026-12-14 : 34 tests bitgate.com ont `pm.mtasv.net` (Return-Path partagé de
Postmark) pour domaine d'envoi ; deux clients sans rapport de ce routeur partagent un même fil.
- Verifier : `grep -c "where('sending_domain', \$domain)" app/Services/SpamAlertService.php` (1 = ouvert tant que les domaines partagés ne sont pas écartés)

## T-071 [NORMAL][ui] Refus de création de test en anglais en dur

13 messages `'message' => '…'` en anglais en dur dans `TestController` (compté le 2026-12-14), affichés
tels quels par `welcome.blade.php` (zone d'erreur), plus les replis JS « Error » et « Network error ».
Rapporté par ui-consistency-reviewer et business-rules-scope-reviewer. Les remplacer par des clés
`lang/fr` et `lang/en` ; aucun texte ne doit suggérer d'utiliser une autre adresse.
- Verifier : `grep -cE "'message' => '[A-Z]" app/Http/Controllers/TestController.php app/Models/VerificationRateLimit.php` (un total supérieur à 0 = ouvert)

## T-072 [NORMAL][crm] Événement de timeline HubSpot « Inbox test completed » : faisabilité

Demandé par les commerciaux le 2026-12-14. Aucun code de timeline ; le jeton actuel est celui d'une app
privée (`config/services.php`). Les modèles d'événements de timeline semblent réservés aux apps publiques
d'un compte développeur : non vérifié, à confirmer dans le portail et la documentation HubSpot.
- Verifier : manuel : décision écrite (faisable avec le jeton actuel, ou pas)

## T-073 [NORMAL][config] Défauts des quotas dans le code (50/100) différents des valeurs réelles (10/20)

`config/mailsoar.php` et 6 replis dans `app/` restituent 50 tests par adresse et 100 par IP, alors que
le dev et la production tournent à 10 et 20 (`.env`, vérifié le 2026-12-10). Un serveur sans ces
variables a des quotas 5 fois plus lâches.
- Verifier : `grep -rnE "rate_limit_per_(email|ip)', (50|100)" app | wc -l` (plus de 0 = ouvert)

## T-074 [NORMAL][outillage] plan_files garde une virgule finale après un chemin

Une puce « - `a.php`, `b.php` » donne `a.php,` (`.claude/hooks/plan-lib.sh`, motif de début de puce) :
le verrou de plan signale ensuite ce fichier comme « hors plan ». Rapporté par claude-docs-auditor le
2026-12-14, reproduit.
- Verifier (affiche 1 = ouvert) :

```bash
printf '%s\n' '## Fichiers prévus' '' '- `a.php`, `b.php`' > /tmp/pf.md
bash -c 'source .claude/hooks/lib/common.sh; source .claude/hooks/plan-lib.sh; plan_files "$(cat /tmp/pf.md)"' | grep -c ','
```

## T-075 [NORMAL][doc] Commentaire du seuil d'alerte : « emails reçus » au lieu de « toutes les boîtes »

Les commentaires de `config/mailsoar.php` (bloc `spam_alert`) parlent d'une part des emails reçus, alors
que le dénominateur est l'ensemble des boîtes du test (`SpamAlertService.php`, `placementCounts`).
Rapporté par business-rules-scope-reviewer le 2026-12-14, confirmé.
- Verifier : `grep -c "emails reçus" config/mailsoar.php` (plus de 0 = ouvert)

## T-076 [NORMAL][securite] Adresses non vérifiées : quota de domaine contourné, une fiche HubSpot par adresse

Une adresse inventée sur un webmail (exempté) ou sur un domaine sans MX (accepté par
`MxDetectionService.php:46-53`) échappe au quota par domaine de T-067 et crée sa propre fiche HubSpot à
l'alerte. Rapporté par laravel-security-reviewer le 2026-12-14. Piste : ne créer une fiche HubSpot que
pour une adresse vérifiée par code ; à décider.
- Verifier : manuel : décision écrite sur la création de fiches pour les adresses non vérifiées

## T-077 [NORMAL][perf] Public Suffix List absente en dev, absence non mémorisée

`storage/app/psl/public_suffix_list.dat` manque sur inbox-dev (présent en production) : le domaine
organisationnel y passe par le repli à deux libellés, et `DmarcAnalyzer::rules()` ne retient pas
l'absence, d'où un avertissement à chaque appel. Rapporté par architecture-steward et
laravel-security-reviewer le 2026-12-14, vérifié.
- Verifier : `test -f storage/app/psl/public_suffix_list.dat; echo $?` (1 = ouvert)
