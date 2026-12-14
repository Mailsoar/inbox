---
todo: T-067
status: approved
approved_at: 2026-12-14
---

# T-067 — Rotation d'adresses : quota par domaine du testeur, une fiche HubSpot par domaine professionnel

## Contexte

**Déclencheur (vérifié en production, lecture seule, du 2026-12-10 au 2026-12-14).**
- **euploading.com, du 9 au 11/12 :** 71 adresses séquentielles, 80 tests, tous vers le domaine d'envoi yes4youth.co.za. Jusqu'à 8 tests par minute, 70 consentements cochés, 71 fiches HubSpot, soit 71 des 79 premières synchros de la période.
  - 1 à 2 IP par jour, exactement 20 tests par IP : la limite par IP a joué.
  - Le quota par adresse est inopérant, puisqu'il y a une adresse par test.
- **bitgate.com, les 29 et 30/11 :** 34 adresses, 12 IP, 28 fiches HubSpot.
- **Les commerciaux voient leurs chiffres de leads faussés** (Clémentine, Larry).
- **Le workflow de Larry ne s'inscrit qu'à la création d'un contact** (fait donné par l'utilisateur) : les doublons à éviter sont les nouvelles fiches d'un même domaine.
- **Un second canal alimente HubSpot, hors de notre code.**
  - Le script HubSpot, injecté par GTM (GTM-PHNHM8D, layout public), collecte le formulaire de test de la page directe et crée un contact à chaque envoi.
  - 37 adresses n'ont jamais été synchronisées par notre code.
  - L'équipe coupe cette collecte dans HubSpot avant le déploiement (décision de l'utilisateur). Sans cela, le volet HubSpot ne regroupe rien sur la page directe.

**Code actuel (sources de vérité).**
- **Quota :** contrôlé deux fois en ligne dans TestController::store (adresse lignes 138-153, IP lignes 156-170), avec un refus JSON en anglais en dur, et compté aux lignes 242-243.
  - VerificationRateLimit a déjà la bonne forme pour l'autre limite : codeRequestRefusal / recordCodeRequest, lignes 94-119.
  - limitFor() choisit entre deux cas, adresse sinon IP (lignes 40-45).
- **Extraction du domaine d'une adresse :** quatre copies (EmailHelper:55, :81 ; SpamAlertService:156, :165).
- **Langue :** store() ne la fixe jamais. La langue par défaut est l'anglais en production, et le formulaire n'envoie pas la langue. Le test reCAPTCHA « dans la langue du visiteur » passe seulement parce qu'il fixe la langue dans le processus de test.
- **Domaine enregistrable :** DmarcAnalyzer::organizationalDomain, à partir de la Public Suffix List. La liste est présente en production, absente en dev et en test, qui utilisent un repli à deux libellés. Pour un domaine qui est lui-même un suffixe public (co.uk, github.io), la méthode renvoie null.
- **Webmails :** les lignes b2c de email_providers, identiques en dev et en production, avec un cache versionné par EmailProvider::cacheVersion(). Il manque hotmail.fr, outlook.fr, live.fr, aol.com, etc. onmicrosoft.com n'est pas dans la PSL : tous les tenants Microsoft 365 partageraient un domaine.
- **Synchro HubSpot :** SpamAlertService::syncHubSpot, à l'alerte seulement, recherche par e-mail brut.
  - HubSpotLeadService::properties() mélange des propriétés de test et des propriétés de personne.
  - Un échec HubSpot ne bloque jamais l'alerte Slack : le catch(Throwable) renvoie false et la note demande une saisie manuelle.
- **File des alertes :** jusqu'à 8 queue:work en parallèle (WatchEmailsCommand). SendSpamAlertJob : tries 3, backoff 60/300, timeout 30 s.
  - Le verrou de cache sur fichier est une entrée qui expire : un worker tué le laisse pris jusqu'à son expiration.
  - Modèle de verrou existant : OAuthTokenService:47 (lock 60, block 8).
- **visitor_email** est stocké tel que saisi, casse comprise.
- **gdpr:erase** présente chaque hubspot_contact_id comme « fiche à effacer ».
- **POST /test/check-limits** n'a aucun appelant. Il est public et sans throttle, et révèle le quota restant de n'importe quelle adresse.

**Résultat attendu.**
1. **Un quota de 20 tests par jour et par domaine professionnel**, le 21e étant refusé.
   - Il est compté sur le domaine enregistrable, avant toute recherche DNS.
   - Webmails et domaines de tenants partagés exemptés.
   - Refus traduit FR/EN, sans inviter à changer d'adresse.
   - La page « mes tests » affiche le plus petit des restants.
2. **Une seule fiche HubSpot par domaine professionnel.**
   - Le premier testeur alerté sans fiche la crée.
   - L'alerte d'un collègue sans fiche ne met à jour sur cette fiche que le taux, le score, le domaine d'envoi, la date d'alerte et le compteur. Jamais les liens de son test, sa langue, son consentement, la base légale, le cycle de vie, le propriétaire ou son e-mail.
   - Aucune nouvelle fiche, donc aucun nouveau workflow. Les webmails gardent une fiche par adresse.
   - Le consentement d'un collègue reste dans marketing_consents (export newsletter) et ne va pas dans HubSpot.

**Limites acceptées, à écrire dans la doc.**
- Une adresse non vérifiée sur un webmail, ou sur un domaine inventé sans MX, échappe au quota de domaine. Seuls le quota par IP et reCAPTCHA (T-069) s'y opposent.
- Les sous-domaines de la section privée de la PSL (x.github.io) comptent chacun comme un domaine.
- N'importe qui peut épuiser le quota d'un domaine visé jusqu'à minuit : risque accepté par l'utilisateur.
- La fiche du domaine n'est retrouvée que tant qu'un test local la référence, soit la rétention : 90 jours en production, 7 en dev.

## Challenge

**feature-challenger : RESHAPE à deux reprises.** Réponses de l'utilisateur :
- **Repère :** le domaine de l'adresse du testeur, ramené au domaine enregistrable. Pas le domaine d'envoi, que pm.mtasv.net partage entre les clients de Postmark.
- **Domaine d'envoi :** rien pour l'instant ; il n'est connu qu'à la réception du premier e-mail.
- **HubSpot :** seuls les tests en alerte, comme aujourd'hui (intérêt légitime). Le compteur compte les alertes rattachées à la fiche.
- **Quota :** 20 tests par jour et par domaine, réglable.
- **La fenêtre de 60 jours de Larry est abandonnée :** le workflow ne part qu'à la création, le regroupement suffit.
- **Volet quota et volet HubSpot dans un seul chantier**, sans blocage immédiat d'euploading.com dans l'admin.
- **Volet HubSpot :**
  - la fiche du testeur d'abord, celle du domaine seulement s'il n'en a pas ;
  - après la rétention, sans trace locale, une nouvelle fiche ;
  - lien local dans une colonne dédiée, tests.hubspot_domain_contact_id ;
  - les liens du test (rapport, admin) ne sont pas écrits sur la fiche du domaine.
- **Blocage d'un domaine par un tiers :** risque accepté, sans parade.
- **Collecte des formulaires par HubSpot via GTM :** l'équipe la coupe dans HubSpot avant le déploiement.

## Fichiers prévus

**Commit 1 — refactor des quotas de test et langue de POST /test (REFACTOR-FIRST)**
- `app/Helpers/EmailHelper.php` — domainOf() : domaine après le dernier @, en minuscules, sans point final ; il remplace les copies d'EmailHelper.
- `app/Services/SpamAlertService.php` — domainOf() et isExcluded() passent par EmailHelper::domainOf().
- `app/Models/VerificationRateLimit.php` — testQuotaRefusal() et recordTest(), sur le modèle de codeRequestRefusal ; limitFor() devient un match exhaustif qui lève sur un type inconnu ; messages actuels conservés ; docblock de classe à jour.
- `app/Http/Controllers/TestController.php` — store() appelle testQuotaRefusal/recordTest ; la langue est fixée en tête de la branche AJAX (champ lang de la requête parmi fr/en, puis session, puis navigateur) ; checkLimits est supprimé.
- `routes/web.php` — suppression de la route test.check-limits.
- `resources/views/welcome.blade.php` — le fetch envoie lang avec la langue de la page.
- `tests/Feature/PublicTestCreationTest.php`
- `tests/Feature/RoutesResolveTest.php`

**Commit 2 — quota par domaine professionnel**
- `app/Helpers/EmailHelper.php` — businessDomain() et webmailDomains().
  - businessDomain() renvoie null pour une saisie illisible, ou si le domaine brut ou enregistrable est un webmail ou un tenant partagé.
  - Sinon il renvoie le domaine enregistrable, et à défaut (suffixe public) le domaine brut : jamais d'échec silencieux.
  - webmailDomains() lit les domaines des lignes b2c de email_providers, sans filtre is_active ni is_valid et en tolérant domains null. Il met le résultat en cache sous la version d'EmailProvider, puis ajoute la liste de config et la variable d'environnement.
- `app/Models/EmailProvider.php` — PHPDoc : changer provider_type change aussi le quota et le regroupement HubSpot.
- `app/Services/DomainAuthentication/DmarcAnalyzer.php` — docblock d'organizationalDomain : nouvel appelant.
- `database/migrations/2026_12_14_090000_add_free_mail_domains_to_email_providers.php` — ajoute aux lignes existantes, par name, les domaines qui leur appartiennent (outlook : hotmail.fr, outlook.fr, live.fr… ; yahoo : yahoo.co.uk…) ; down() les retire ; incrément de la version du cache.
- `database/schema/pgsql-schema.sql` — ligne de cette migration dans migrations (COPY, séparateurs tabulation) et setval.
- `config/mailsoar.php` — rate_limit_per_domain (RATE_LIMIT_PER_DOMAIN, 20) ; free_email_domains (liste des webmails sans ligne provider, plus onmicrosoft.com) ; free_email_domains_extra (FREE_EMAIL_DOMAINS, CSV éclaté à la lecture).
  - Commentaires : l'unité, la limite (le 21e est refusé), l'exemption, le sens d'échec (un webmail oublié partage 20 tests par jour) et le lien avec test_retention_days.
- `app/Models/VerificationRateLimit.php` — type domain vers test_domain, limite lue en config sans second défaut ; testQuotaRefusal() prend le domaine.
- `app/Http/Controllers/TestController.php` — calcul du domaine et contrôle avant le Validator, à côté de l'IP ; recordTest après création ; refus journalisé avec le domaine seul ; « mes tests » affiche le plus petit restant et la remise à zéro de la limite qui s'applique.
- `resources/views/test/my-tests.blade.php` — si le libellé du quota doit changer.
- `lang/fr/messages.php` — clé verification.test_limit_domain.
- `lang/en/messages.php` — même clé.
- `.env.example` — RATE_LIMIT_PER_DOMAIN=20 et FREE_EMAIL_DOMAINS en commentaire.
- `README.md` — quotas (défauts du code et valeurs de production), lignes 261-262, limites acceptées.
- `CHANGELOG.md`
- `.claude/agents/architecture-steward.md` — quotas : trois types.
- `.claude/agents/business-rules-scope-reviewer.md` — quota par domaine et exemption.
- `.claude/agents/gdpr-compliance-reviewer.md` — compteurs : adresse, IP, domaine.
- `.claude/agents/ui-consistency-reviewer.md` — clés de refus.
- `tests/Feature/BusinessDomainTest.php`
- `tests/Feature/PublicTestCreationTest.php`
- `tests/Feature/LegacyMigrationsTest.php`

**Commit 3 — une fiche HubSpot par domaine professionnel**
- `database/migrations/2026_12_14_100000_add_hubspot_domain_contact_id_to_tests.php` — colonne varchar(32) nullable ; up() et down() gardés par hasColumn.
- `database/schema/pgsql-schema.sql` — colonne après hubspot_contact_id, ligne COPY et setval.
- `app/Models/Test.php` — méthode ou scope qui donne la fiche HubSpot connue d'un domaine.
  - Elle lit COALESCE(hubspot_contact_id, hubspot_domain_contact_id) avec un préfiltre lower(visitor_email) LIKE.
  - Elle sélectionne seulement id, visitor_email et les deux ids, du plus récent au plus ancien, puis fait le contrôle exact businessDomain() en PHP.
- `app/Services/HubSpotLeadService.php`
  - find() accepte un id (idProperty).
  - properties() est scindé en propriétés de test et propriétés de personne. Les liens du test, la langue, le consentement, la base légale, le remplissage si vide, le cycle de vie et l'e-mail ne vont qu'à la fiche du testeur.
  - updateDomainContact() lit la fiche par id pour le compteur et le propriétaire. Il ne fait un PATCH que sur le taux, le score, le domaine d'envoi, la date d'alerte et le compteur. Il renvoie null sur 404 ; un 429 lève une exception.
  - PHPDoc de classe réécrite.
- `app/Services/SpamAlertService.php` — syncHubSpot :
  - la garde de nouvelle tentative lit les deux colonnes ; une alerte rattachée renvoie une forme « domaine » ;
  - le verrou est pris hors du catch, uniquement pour un domaine professionnel. Clé : un hachage du domaine. Durée de vie 60 s, attente 3 s. Un échec d'acquisition lève une exception, ce qui rend la réservation et fait retenter le job ; au dernier essai, il renvoie false et l'alerte part avec la note de saisie manuelle ;
  - sous le verrou : fiche du testeur, sinon fiche du domaine, sinon création ; écriture de la bonne colonne avant de libérer le verrou ;
  - journaux : identifiant du test, domaine et id de fiche, jamais l'adresse ;
  - note Slack « HubSpot: added to the existing contact for acme.com », sans l'adresse d'un autre testeur, avec le bouton vers la fiche ;
  - docblock et forme du retour à jour.
- `app/Jobs/SendSpamAlertJob.php` — timeout 90 s ; il transmet « dernier essai » au service.
- `app/Console/Commands/GdprEraseCommand.php` — un test rattaché à une fiche de domaine est signalé comme « fiche d'un autre testeur du domaine, aucune donnée nominative de cette adresse, ne pas la supprimer », jamais comme « fiche à effacer » ; il est compté à part dans le journal ; docblock à jour.
- `config/mailsoar.php` — commentaire de test_retention_days : il borne aussi le regroupement HubSpot.
- `docs/HUBSPOT.md`
  - Contenu : quand la synchro a lieu, une fiche par domaine professionnel et par adresse pour les webmails.
  - Les propriétés de test et de personne, la signification du compteur, la limite de la rétention.
  - Les libellés à corriger dans HubSpot et la collecte des formulaires à couper.
- `README.md` — ligne 175, gdpr:erase.
- `CHANGELOG.md`
- `.claude/agents/gdpr-compliance-reviewer.md` — inventaire de la colonne, regroupement HubSpot, sortie de gdpr:erase.
- `tests/Concerns/BuildsAlertScenarios.php` — scenario() sorti de PlacementRuleTest et partagé.
- `tests/Feature/PlacementRuleTest.php`
- `tests/Feature/SpamAlertHubSpotTest.php`
- `tests/Feature/GdprEraseTest.php`
- `tests/Feature/LegacyMigrationsTest.php`

**Commit 4 — clôture**, une fois que chaque constat de revue a un statut : suppression de l'item T-067 et du plan.

## Backlog

Commit 0, avant le commit du plan : il crée l'item T-067 et les items suivants, chacun avec ses étiquettes et une preuve qui puisse se lire « fermé ». L'en-tête passe à « Prochain ID : T-078 », et le contrôle `node scripts/todo-ids.mjs --check` se lance à la main.
- **T-067 [BLOQUANT][metier]** — ce chantier. Preuve : test_domain absent de VerificationRateLimit.
- **T-068 [BLOQUANT][rgpd]** — consentement non vérifié envoyé à HubSpot comme « Freely given consent ». Comprend le nettoyage des quelque 70 consentements scriptés déjà dans HubSpot et dans marketing_consents (décision de l'utilisateur).
- **T-069 [BLOQUANT][securite]** — clés reCAPTCHA absentes en production, et une absence silencieuse : à rendre visible. À faire avant le déploiement de T-067.
- **T-070 [NORMAL][alertes]** — fils Slack groupés sur un domaine d'envoi partagé par un routeur (pm.mtasv.net).
- **T-071 [NORMAL][ui]** — refus de TestController en anglais en dur : 13 chaînes, plus les replis JS « Error » et « Network error ». Interdit de suggérer « use a different email ».
- **T-072 [NORMAL][crm]** — faisabilité d'un événement de timeline HubSpot avec le jeton d'app privée (manuel).
- **T-073 [NORMAL][config]** — défauts de quotas du code (50/100) différents des valeurs réelles (10/20) ; 6 copies dans app/.
- **T-074 [NORMAL][outillage]** — plan_files garde une virgule finale (.claude/hooks/plan-lib.sh, lignes 86-87).
- **T-075 [NORMAL][doc]** — le commentaire du seuil d'alerte dit « emails reçus » alors que le dénominateur est l'ensemble des boîtes.
- **T-076 [NORMAL][securite]** — les adresses non vérifiées (webmail inventé, domaine sans MX) échappent au quota de domaine et créent une fiche HubSpot chacune ; ne créer une fiche que pour une adresse vérifiée ?
- **T-077 [NORMAL][perf]** — PSL absente en dev, et DmarcAnalyzer::rules() ne mémorise pas son absence : un avertissement à chaque appel.

## Verdict architecture-steward

**REFACTOR-FIRST.**
- Le contrôle du quota de test est recopié deux fois dans TestController::store ; le plan en aurait ajouté une troisième.
- L'extraction du domaine existe en quatre copies.
- Le commit 1 extrait d'abord testQuotaRefusal / recordTest dans VerificationRateLimit, sur la forme de codeRequestRefusal, et domainOf() dans EmailHelper.
- Les volets s'appuient ensuite sur ces chemins canoniques. businessDomain va dans EmailHelper ; organizationalDomain reste dans DmarcAnalyzer, déjà déclaré seule définition partagée.
- Cache::lock suit le modèle d'OAuthTokenService. pg_advisory est rejeté : il garderait une transaction ouverte pendant les appels HubSpot.
- La fiche du domaine passe par une méthode de Test, sans colonne de domaine.
- Les domaines d'un provider existant vont dans sa ligne ; la config ne sert que pour les webmails sans ligne.

Revue du plan aussi par :
- business-rules-scope-reviewer ;
- gdpr-compliance-reviewer ;
- laravel-security-reviewer ;
- laravel-best-practices ;
- laravel-performance-reviewer ;
- ui-consistency-reviewer ;
- documentation-maintainer ;
- claude-docs-auditor.

Leurs constats vérifiés sont intégrés ci-dessus. Les agents lisent leurs fichiers au démarrage de la session : les revues des commits 2 et 3 travailleront encore sur les anciens faits, ce que leur brief doit rappeler.

## Représentation (tests d'abord)

Écrits avant le code, rouges sur le code actuel (rouge noté dans chaque commit), puis verts. Base inbox_testing uniquement.

**Commit 1**
- Visiteur français dans l'iframe, sans session, lang=fr dans la requête : le refus reCAPTCHA est en français. Le test reCAPTCHA existant ne fixe plus la langue dans le processus.
- POST /test/check-limits répond 404.
- limitFor sur un type inconnu lève une exception.
- Les tests de quota existants restent verts : le refactor ne change pas le comportement.

**Commit 2**
- **BusinessDomainTest** (Feature, avec RefreshDatabase, lignes b2c insérées dans le test, cache vidé) :
  - acme.com, mail.acme.com et Bob@ACME.com donnent acme.com ;
  - gmail.com (ligne b2c), aol.com (config), un domaine passé par FREE_EMAIL_DOMAINS et x.onmicrosoft.com donnent null ;
  - a@co.uk ne donne pas null ;
  - une saisie illisible donne null ;
  - modifier un provider (nouvelle version du cache) change la réponse ;
  - cas choisis pour donner le même résultat avec la PSL et avec le repli.
- **Création publique** (rate_limit_per_domain à 2, IP large) :
  - a@acme.com et b@mail.acme.com passent, c@acme.com est refusé RATE_LIMIT_EXCEEDED, en français avec lang=fr et en anglais sinon, sans « different » ;
  - trois adresses gmail.com passent ;
  - une création en échec ne consomme pas le quota du domaine ;
  - le refus journalise le domaine, pas l'adresse ;
  - au refus, aucune analyse MX : MxDetectionService est simulé et ne doit pas être appelé.
- **« Mes tests »** : quota du domaine épuisé, la page affiche 0 restant.
- **Migration email_providers** : up() ajoute les domaines aux lignes existantes, down() les retire.

**Commit 3**
- **SpamAlertHubSpotTest** (scénario partagé, Http::fake HubSpot et Slack) :
  - **Fiche du domaine :**
    - Alice@acme puis bob@acme, tous deux en alerte : un seul POST de création.
    - L'alerte de bob fait un PATCH sur la fiche d'alice, compteur à 2. Le test de bob a hubspot_domain_contact_id renseigné et hubspot_contact_id vide.
    - Le PATCH de bob, qui a coché le consentement, ne contient que le taux, le score, le domaine d'envoi, la date d'alerte et le compteur. Ni liens, ni langue, ni consentement, ni base légale, ni cycle de vie, ni propriétaire, ni e-mail.
    - Le test d'alice est supprimé mais celui de bob reste : l'alerte de carol va sur la même fiche (lecture des deux colonnes).
    - Bob@ACME.com retrouve la fiche malgré la casse.
  - **Autres chemins :**
    - Un testeur qui a sa propre fiche la met à jour comme aujourd'hui.
    - Deux adresses gmail.com donnent deux fiches.
    - Fiche du domaine disparue (404 au PATCH) : une fiche est créée pour bob.
  - **Nouvelles tentatives et verrou :**
    - Une nouvelle tentative du job pour bob ne refait aucun appel HubSpot, et la note Slack dit « existing contact for acme.com ».
    - Verrou déjà pris : exception, aucun appel HubSpot, réservation rendue.
    - Verrou pris au dernier essai : l'alerte part avec la note de saisie manuelle, sans exception.
  - **Note Slack et journaux :** la note ne contient l'adresse d'aucun autre testeur, et les journaux ne contiennent aucune adresse.
- **GdprEraseTest** : effacer bob, rattaché à la fiche X, ne présente jamais X comme « Fiche HubSpot à effacer » et dit de ne pas la supprimer.
- **Migration de la colonne :** la colonne existe après RefreshDatabase, et down() puis up() fait l'aller-retour.

## Définition de fini

- **Commits :** les commits 1 à 3 portent les trailers Todo: T-067 et Tests: ….
- **Tests :** suite complète verte sur inbox_testing, rouge prouvé à chaque commit.
- **Migrations sur inbox (dev) :** seulement sur accord explicite de l'utilisateur, après l'enregistrement de la revue du commit qui les porte. migrate:status est vérifié avant (aucune autre migration en attente ; celle de T-049 a déjà tourné), puis lancement par php artisan migrate. Dump à jour dans le même commit.
- **Documentation :** config, .env.example, README, CHANGELOG, docs/HUBSPOT.md, PHPDoc et fichiers d'agents décrivent les nouvelles règles.
- **Backlog :** items T-067 à T-077 dans todo.md (commit 0).
- **Revues :** les revues post-commit sont enregistrées avec leurs rapports, et chaque constat bloquant a un statut.
- **Clôture :** le commit 4 supprime l'item et le plan.
- **Hors code, signalé à l'utilisateur :**
  - Préconditions du déploiement :
    - collecte de « #test-form » (et du formulaire « mes tests ») coupée dans HubSpot par l'équipe ;
    - clés reCAPTCHA (T-069) ;
    - RATE_LIMIT_PER_DOMAIN dans le .env de production, puis config:cache ;
    - migrations en production.
  - Libellés HubSpot : le compteur et la date doivent dire « alertes rattachées à cette fiche ».
  - Une phrase dans la politique de confidentialité : le test d'une adresse professionnelle est rattaché à la fiche existante de la société.
  - Nettoyage dans HubSpot des 71 fiches euploading.com (équipe) et des consentements (T-068).
  - Item T-049 : sa migration a tourné en dev, il reste la production.

## Vérification

- **Langue et quota, en conditions réelles sur https://inbox-dev.myaeda.com :**
  - Pour vérifier le chemin de production, copier d'abord dans le stockage du dev la PSL de la production (lecture seule là-bas), avec l'accord de l'utilisateur. Sinon, le dire.
  - Passer temporairement RATE_LIMIT_PER_DOMAIN=1 dans le .env du dev (pas de cache de config en dev).
  - Lancer un vrai test depuis la page FR, puis un second depuis une autre adresse du même domaine professionnel : refus en français. Même chose depuis la page EN.
  - Un test depuis une adresse gmail.com passe, et « mes tests » affiche le plus petit restant.
  - Remettre la valeur.
- **HubSpot et effacement :** le dev n'a ni jeton HubSpot ni Slack.
  - Dans php artisan tinker, à l'intérieur de DB::transaction : jeton factice en config, Http::fake, SpamAlertService sur deux tests réels du dev du même domaine.
  - Dans la même transaction, Artisan::call('gdpr:erase', [..., '--dry-run' => true]).
  - Lire les requêtes envoyées et la sortie, puis annuler la transaction : aucune écriture ne reste dans inbox.
- **Production, après le déploiement (décision de l'utilisateur) :** au prochain domaine qui revient avec une autre adresse, une seule fiche, le compteur qui monte, la note Slack « existing contact for <domaine> », et le workflow de Larry qui ne repart pas.
