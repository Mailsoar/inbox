# TODO — chantiers ouverts

> Prochain ID : T-063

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

## T-001 [BLOQUANT][tests] La suite de tests est rouge : 14 échecs dans les anciens fichiers de tests

Constaté le 2026-12-04 à la mise en place de la base `inbox_testing` : tests obsolètes par rapport au
schéma et au code (`QueryException` dans `RateLimitTest`, `BadMethodCallException` dans
`EmailProviderTest`, redirections 302 dans `AdminAuthTest` et `ExampleTest`). Le pre-push la fait
tourner et la refusera rouge à partir de `SUITE_ENFORCE_FROM` (`.claude/guards.conf`, 2026-12-11).

Caractérisé par l'audit du 2026-12-04 : 13 échecs viennent de tests obsolètes (colonne `type` devenue
`provider_type`, `EmailProvider::patterns()` supprimé, `RateLimit` devenu alias de
`VerificationRateLimit`, préfixe `MS-`, `isTimedOut()` lit `timeout_at`) ; 1 est un vrai défaut
(`AdminAuthTest::test_inactive_admin_cannot_access_dashboard`, voir T-010).

- Verifier : manuel : `php artisan test` (après `php artisan config:clear` si `bootstrap/cache/config.php` existe) ; ouvert tant que « failed » apparaît. Un agent d'audit ne peut pas la lancer (écriture).




## T-005 [NORMAL][docs] Le README décrit MySQL/MariaDB, le projet tourne sur PostgreSQL

`README.md` (section Installation) annonce MySQL 5.7+ / MariaDB, alors que `.env` utilise `pgsql`,
que le schéma de base est `database/schema/pgsql-schema.sql` et que l'installation sur base vide
passe par ce dump (2026-12-04).

- Verifier : `grep -c -i 'mysql' README.md` (> 0 = ouvert)

## T-006 [NORMAL][base] `personal_access_tokens` marquée migrée mais absente du schéma

Le dump `database/schema/pgsql-schema.sql` enregistre la migration Sanctum
`2019_12_14_000001_create_personal_access_tokens_table` comme exécutée sans créer la table. Rien ne
l'utilise aujourd'hui (aucun `HasApiTokens`), mais toute future API Sanctum échouerait. Décider :
retirer Sanctum, ou ajouter la table au dump.

- Verifier : `grep -c 'CREATE TABLE public.personal_access_tokens' database/schema/pgsql-schema.sql` (0 = ouvert)





## T-012 [NORMAL][rgpd] La page « Logs » lit un fichier que plus rien n'alimente

Les codes de vérification, adresses de visiteurs, sujets d'emails et `imap_settings` ne sont plus
journalisés (2026-12-04, T-008 et T-033) ; le `.env` est passé en `LOG_CHANNEL=daily`. Mais
`Admin/LogsController.php` lit toujours `laravel.log` : la page « Logs » montre un journal figé.
Rétention des fichiers quotidiens à fixer (`LOG_DAILY_DAYS`, 14 par défaut).
- Verifier : `grep -c "logs/laravel.log" app/Http/Controllers/Admin/LogsController.php` (> 0 = ouvert)

## T-015 [NORMAL][architecture] Quatre copies de `determinePlacement`, deux de `parseEmailAuthentication`

`EmailProcessingOrchestrator.php:305`, `GenericImapService.php:166`, `ImapRealtimeService.php:318`,
`ImapIdleService.php:408` ; `parseEmailAuthentication` dans `ProcessEmailAddressJob.php:384` et
`OptimizedEmailCheckService.php:662`, qui divergent (contrôle SPF). Rapporté par l'agent
architecture-steward le 2026-12-04, non revérifié.

- Verifier : `grep -rl 'function determinePlacement' app | wc -l` (> 1 = ouvert)

## T-016 [NORMAL][métier] Deux limiteurs sur la même table, seuils de test en production

Depuis le 2026-12-04 (revue r2) les deux compteurs ont leurs propres lignes : quota de création
(`VerificationRateLimit`, types `test_email`/`test_ip`, remis à zéro à minuit) et envoi des codes
« mes tests » (`VerificationRateLimiter`, types `email`/`ip`, 3/5 sur 24 h glissantes) ; le quota
compte de nouveau à partir du deuxième jour. Reste : deux classes pour un même concept, et des seuils
de création à 50/100 (`config/mailsoar.php:9-10`, « Increased for testing ») alors que les replis du
modèle disent 10/20. Seuils à décider, classes à fusionner (lot 5).

- Verifier : `ls app/Models/VerificationRateLimit.php app/Services/VerificationRateLimiter.php 2>/dev/null | wc -l` (2 = ouvert)

## T-017 [NORMAL][métier] Le statut `timeout` n'a pas la même définition partout

Les balayages couvrent `pending` et `in_progress` (`OptimizedEmailCheckService.php:640`), mais
`Test::isTimedOut` et `scopeTimedOut` seulement `pending` (`Test.php:103-117`) ; quatre écrivains de
`timeout`, cinq de `completed`. Rapporté par l'agent architecture-steward le 2026-12-04, non revérifié.

- Verifier : `sed -n 100,120p app/Models/Test.php | grep -c in_progress` (0 = ouvert)

## T-018 [NORMAL][docs] Docs obsolètes : commandes IMAP IDLE inexistantes, orchestrateur non planifié

`docs/IMAP_IDLE_SETUP.md:20-30` et `config/supervisor/imap-idle.conf:2` citent `imap:idle-listener` /
`imap:idle-manager`, qui n'existent pas ; `docs/ORCHESTRATOR.md` présente `emails:process` comme
chemin principal alors que `app/Console/Kernel.php` planifie `emails:process-optimized`. Rapporté par
les agents de revue le 2026-12-04, non revérifié. Audit du 2026-12-04 : `docs/ORCHESTRATOR.md:96-97`
conseille même une 2e ligne de crontab lançant `emails:process` chaque minute, en plus du démon et du
planificateur — qui suivrait la doc épuiserait le quota de connexions des fournisseurs.

- Verifier : `grep -c 'imap:idle-' docs/IMAP_IDLE_SETUP.md config/supervisor/imap-idle.conf | grep -vc ':0$'` (> 0 = ouvert ; l'ancienne preuve ne pouvait jamais lire « fermé »)

## T-019 [BLOQUANT][boîtes] Limites de connexion, `backoff_until` et suivi des connexions jamais appliqués

`OptimizedEmailCheckService.php:144`, `:256-317`, `:543-578` : la limite horaire par fournisseur, le
backoff et le suivi de connexion ne s'exécutent que dans `processAccountBatch()`, que rien n'appelle ;
le chemin réel (jobs) ne les applique pas — risque de blocage des comptes du panel par les
fournisseurs. Rapporté par l'agent performance le 2026-12-04, non revérifié.

- Verifier : `grep -rn 'processAccountBatch(' app | grep -v 'function processAccountBatch' | wc -l` (0 = ouvert)

## T-020 [NORMAL][boîtes] Un compte à mot de passe désactivé après un seul échec, alerte Slack jamais émise

`CheckEmailConnectionsCommand.php:34`, `:121-131`, `:172-175` : désactivé au premier échec puis exclu
des contrôles suivants, son compteur ne peut jamais atteindre 2. Rapporté par l'agent performance le
2026-12-04, non revérifié.

- Verifier : `sed -n 115,135p app/Console/Commands/CheckEmailConnectionsCommand.php` (manuel : lire le seuil et l'exclusion)

## T-021 [NORMAL][exploitation] Files `domain-analysis` et `alerts` drainées par le seul démon `emails:watch`

`WatchEmailsCommand.php:51` les draine ; le planificateur de secours (`ProcessEmailAddresses.php:77`)
ne draine que `email-addresses`. Démon arrêté = ni analyse de domaine ni alerte. Aucune
documentation Supervisor pour `emails:watch` (`docs/CRON_SETUP.md` obsolète). Rapporté par l'agent
performance le 2026-12-04, non revérifié.

- Verifier : `grep -c "domain-analysis" app/Console/Commands/ProcessEmailAddresses.php` (0 = ouvert)










## T-033 [NORMAL][rgpd] Opposition au contact commercial, durée de la fiche HubSpot : à décider

Le 2026-12-04, journaux, Slack (adresse masquée), `.env.example`, `GmailService`, `GenericImapService`
et preuve de consentement (texte enregistré au moment du choix, table `marketing_consents`) sont
corrigés. Restent deux décisions :
- `lang/fr/messages.php:15` promet un droit d'opposition au contact commercial ; rien ne l'enregistre et
  chaque alerte crée ou met à jour le lead HubSpot (`HubSpotLeadService.php`, `syncSpamLead`).
  La désinscription marketing (T-013) ne couvre pas ce cas : intérêt légitime, pas consentement.
- La fiche HubSpot garde taux de spam, score, domaine et URL au-delà de la rétention de 7 jours, sans
  mention dans les textes (`HubSpotLeadService.php`, `properties`).
- Désinscription (revue r3, PLAUSIBLE) : `withdrawMarketingConsent` passe `mailsoar_marketing_consent`
  à false et la base légale à l'intérêt légitime, sans toucher au statut d'abonnement HubSpot. Si les
  listes marketing ne filtrent pas sur cette propriété, la personne continue de recevoir les emails.
  À vérifier dans HubSpot (construction des listes), ou désabonner via l'API des préférences.
- Consentements antérieurs à la table `marketing_consents` dont les tests sont déjà purgés : présents
  seulement dans HubSpot, sans lien de désinscription dans « mes tests ».

- Verifier : manuel : l'item se ferme quand chaque puce est corrigée ou décidée

## T-034 [NORMAL][métier] Durées annoncées au visiteur différentes des durées réelles

- Historique « 30 derniers jours / 50 tests » (`lang/*/messages.php:95-96,356,435-436`,
  `TestController.php:788`) alors que `tests:clean` supprime à 7 jours (`config/mailsoar.php:17`).
- « Se souvenir de cet appareil 90 jours » (clé `remember_device`, inutilisée) contre 30 jours en dur
  (`TestController.php:701-715`).
- « Résultats 5 à 10 minutes après l'envoi » contre la règle réelle : 80 % des boîtes ou 120 s
  (`config/mailsoar.php:23-24`).
- `EMAIL_RETENTION_DAYS` et `MAX_EMAIL_SIZE_KB` documentés mais lus nulle part.

Rapporté par trois agents (audit du 2026-12-04), non revérifié.

- Verifier : `grep -c 'subDays(30)' app/Http/Controllers/TestController.php` (> 0 = ouvert tant que la rétention est de 7 jours)


## T-036 [NORMAL][métier] `DEFAULT_TEST_SIZE` jamais lu, 10 boîtes en dur ; un test peut partir sans aucune boîte

`TestController.php:229` passe `test_size` ; `TestService::createTest` ne le lit pas et appelle
`selectAccountsForTest` avec `$limit = 10` (`TestService.php:44,101`). La garde `NO_ACCOUNTS` compte
tous les comptes actifs, mais la sélection b2c/b2b stricte peut n'en rendre aucun : test créé avec
`expected_emails=0` (PLAUSIBLE). Les valeurs par défaut des limites se contredisent (50/100 dans la
config « Increased for testing », 10/20 dans le modèle et `.env`, 50 dans `checkLimits`). Revérifié le
2026-12-04 pour `test_size` (aucune occurrence dans `TestService.php`).

- Verifier : `grep -c 'test_size' app/Services/TestService.php` (0 = ouvert)

## T-037 [BLOQUANT][métier] SPF, DMARC et BIMI analysés sur le domaine de signature DKIM, pas sur celui de l'expéditeur

`SendingDomainAnalyzer.php:41` : `$domain = $signatures[0]['d'] ?? $fromDomain`. Un envoi via un ESP
(d=sendgrid.net, mcsv.net…) montre au visiteur le SPF/DMARC/BIMI de l'ESP ; ce domaine devient
`tests.sending_domain`, qui regroupe les fils Slack et alimente la propriété HubSpot. Revérifié le
2026-12-04 (lecture du code).

- Verifier : `grep -cF "\$signatures[0]['d'] ?? \$fromDomain" app/Services/SendingDomainAnalyzer.php` (1 = ouvert)

## T-038 [NORMAL][métier] Le score peut déclarer conforme une authentification qui ne l'est pas

Rapporté par business-rules-scope-reviewer (audit du 2026-12-04), non revérifié :
- `DmarcAnalyzer.php:68,123` ignore `sp=` quand la politique vient du domaine organisationnel.
- `ComplianceScoreService.php:234-263` (`pruneContradicted`) retire la recommandation SPF/DKIM/DMARC
  dès que l'enregistrement DNS existe, même si toutes les boîtes ont rapporté `fail`.
- `EmailAuthenticationParser.php:102,126,149` : un pass DKIM non aligné gagne, un pass ARC amont écrase
  le fail du récepteur, une signature sans verdict compte comme pass.
- `SpfAnalyzer.php:198` : `-all\b` non ancré matche dans un nom d'include.
- `DnsResolver.php:35-53` : un timeout ou SERVFAIL vaut « pas d'enregistrement », jamais réessayé.

- Verifier : manuel : reprendre la liste ; l'item se ferme quand chaque puce est corrigée ou rejetée

## T-039 [NORMAL][métier] Règles de filtrage : blocage de domaine par suffixe sans point, CIDR jamais appliqué

`FilterRule.php:99` (`LIKE CONCAT('%', value)`) : une règle `mail.com` bloque gmail.com et hotmail.com ;
`*.x.com` ne bloque que l'apex ; casse et règles allow ignorées. `FilterRuleController.php:75` accepte un
CIDR que `FilterRule.php:69` ne sait pas comparer. Messages d'erreur en français en dur (`:77,84`).
Rapporté par business-rules-scope-reviewer, revérifié le 2026-12-04 pour le `LIKE`.

- Verifier : `grep -c "LIKE CONCAT('%'" app/Models/FilterRule.php` (> 0 = ouvert)

## T-040 [NORMAL][métier] Les lecteurs du placement ne s'accordent pas

Le score crédite promotions/updates/forums à 70 %, les barres par fournisseur et le titre « x/total en
inbox » ne comptent que `inbox` (`ComplianceScoreService.php:360`, `results-body.blade.php:46`) ;
l'alerte spam divise par les emails reçus, la page publique par les boîtes (2 reçus sur 10, tous deux en
spam → Slack annonce 100 %). Sans `sending_domain`, le fil Slack retombe sur le domaine du visiteur et
mélange les prospects gmail.com (`SpamAlertService.php:145,180`, PLAUSIBLE) ; `analyze()` hors du `try`
perd l'alerte sur exception (`:70`) ; un seuil 0 alerte sans aucun email reçu. Rapporté par
business-rules-scope-reviewer (audit du 2026-12-04), non revérifié.

- Verifier : manuel : une seule règle de placement (dénominateur, catégories comptées inbox) utilisée par le score, les barres, le titre et l'alerte

## T-041 [BLOQUANT][boîtes] L'onglet Social de Gmail est refusé par la base : la boîte paraît « non reçue »

`GmailService.php:154` pose `placement = 'social'` ; la contrainte `test_results_placement_check`
(`pgsql-schema.sql:903`) n'accepte que inbox/spam/promotions/updates/forums/other. L'insertion échoue,
l'erreur est avalée (`ProcessEmailAddressJob.php:381`), le pivot reste faux, la boîte est réinterrogée
à chaque cycle jusqu'au timeout. Revérifié le 2026-12-04 (lecture du code et du dump).

- Verifier : `grep 'test_results_placement_check' database/schema/pgsql-schema.sql | grep -c social` (0 = ouvert)

## T-042 [BLOQUANT][boîtes] Outlook et Yahoo ne lisent que les 200 / 50 messages les PLUS ANCIENS du jour

`OutlookService.php:524-527` (`since()->limit(200)`) et `YahooService.php:521-529` (`limit(50)`), avec
l'ordre par défaut de webklex `asc` (`vendor/webklex/php-imap/src/config/imap.php:182`) et un `SINCE` à
la journée : au-delà de 200 (50) messages depuis minuit, l'email de test n'est jamais vu. Ces deux
fournisseurs ne cherchent l'ID que dans le sujet et la partie texte, sensible à la casse
(`OutlookService.php:537-551`) : un email HTML seul n'est pas trouvé. Rapporté par deux agents,
revérifié le 2026-12-04 pour le `limit(200)` ; volume non mesuré (base de dev vide).

- Verifier : `grep -c 'limit(200)' app/Services/EmailServices/OutlookService.php` (> 0 = ouvert)

## T-043 [BLOQUANT][boîtes] Yahoo : une boîte additionnelle remplace l'Inbox dans la recherche

`YahooService.php:72-75` : `$foldersToSearch['inbox'] = $additionalInbox->folder_name` écrase l'Inbox
mappée (et seule la dernière boîte additionnelle survit). Un email arrivé en Inbox n'est plus trouvé.
De même, `GenericImapService.php:50-105` ne cherche jamais les boîtes additionnelles mappées, et sans
mapping cherche partout (corbeille comprise) en classant l'inconnu en inbox (PLAUSIBLE). Revérifié le
2026-12-04 pour Yahoo.

- Verifier : `grep -cF "\$foldersToSearch['inbox'] = \$additionalInbox" app/Services/EmailServices/YahooService.php` (> 0 = ouvert)

## T-044 [BLOQUANT][boîtes] Une panne du fournisseur se lit « email non reçu »

`BaseEmailService.php:32` ignore le retour de `ensureValidToken` ; la recherche Gmail rend `[]` sur
toute erreur HTTP ou exception, sans log (`GmailService.php:104-110,164-166`), comme Outlook (`:579-581`),
Yahoo (`:107-109`) et GenericImap (`:114-116`). Un jeton révoqué ou une panne donne « non reçu » pour
cette boîte à chaque test, sans changer `connection_status`. Rapporté par mailbox-integration-reviewer,
revérifié le 2026-12-04 pour `BaseEmailService.php:32`.

- Verifier : manuel : `searchByUniqueId` lève-t-il une exception typée (authentification / transitoire) que le job enregistre comme erreur ?

## T-045 [NORMAL][boîtes] Un test ne peut plus se terminer si une boîte est désactivée ou si une écriture échoue à mi-chemin

`OptimizedEmailCheckService.php:76-79` ne relève que les comptes actifs, mais `expected_emails` compte
tous les comptes rattachés : un compte désactivé en cours de test fige le test jusqu'au `timeout`.
`ProcessEmailAddressJob.php:288-339` crée le résultat, lance un job, incrémente et met à jour le pivot
sans transaction : un échec après la création bloque le test pour de bon (l'index unique rejette les
reprises, erreur avalée). Rapporté par mailbox-integration-reviewer (audit du 2026-12-04), non revérifié.

- Verifier : manuel : lire `processFoundEmails` (transaction ?) et la condition de fin de test

## T-046 [NORMAL][boîtes] Robustesse des fournisseurs : timeouts, jetons, statuts

Rapporté par mailbox-integration-reviewer (audit du 2026-12-04), non revérifié :
- appels curl Gmail sans `CURLOPT_TIMEOUT`/`CONNECTTIMEOUT`, 429 non géré ;
- les callbacks OAuth (`OAuthController.php:107,264`) écrasent le refresh token par null s'il est omis ;
- aucun verrou autour du rafraîchissement Microsoft (`OAuthTokenService.php:99`), quatre chemins concurrents ;
- `microsoft:repair-accounts` marque `success` sans tester IMAP (`RepairMicrosoftAccounts.php:70`) ;
- `email:check-connections` garde `failed` même si le rafraîchissement Gmail réussit (`:102`) ;
- Outlook ne se déconnecte pas sur ses chemins d'erreur (`OutlookService.php:499,579`) ;
- traduction des dossiers Gmail par sous-chaîne : une boîte additionnelle non reconnue n'est jamais cherchée.

- Verifier : `grep -c CURLOPT_TIMEOUT app/Services/EmailServices/GmailService.php` (0 = ouvert pour la première puce ; les autres : manuel)

## T-047 [BLOQUANT][perf] Une session IMAP par test en attente : N tests simultanés = N connexions par relevé

`ProcessEmailAddressJob.php:237-244` appelle `searchByUniqueId` une fois par test en attente, et chaque
appel ouvre puis ferme sa session (`GenericImapService.php:48,110` ; Outlook recrée son client et
`ensureValidToken` ajoute une session de test). 5 tests qui se chevauchent sur une boîte Outlook ≈
300 à 600 sessions/h contre `max_connections_per_hour=60`. Indépendant de T-019. Rapporté par
laravel-performance-reviewer (audit du 2026-12-04), non revérifié.

- Verifier : manuel : le job ouvre-t-il une seule connexion par compte pour tous ses tests ?

## T-048 [BLOQUANT][perf] `getRealProvider()` sans cache, appelé sur la page publique et à chaque poll de 4 s

`EmailAccount.php:197` → `EmailHelper::detectProviderFromEmail` charge toute la table `email_providers`
et fait une résolution MX non mise en cache pour les domaines personnalisés ; appelé 3 fois par boîte à
chaque poll de `/test/{id}/status` (`TestController.php:380`, `ComplianceScoreService.php:190,347`) et
une fois par compte actif sur la page d'accueil intégrée en iframe (`PublicTestPreview.php:54-59`).
Revérifié le 2026-12-04 (aucun `Cache::` dans `EmailHelper.php`).

- Verifier : `grep -c 'Cache::' app/Helpers/EmailHelper.php` (0 = ouvert)

## T-049 [NORMAL][perf] Requêtes lourdes sur les pages admin et le poll public

Rapporté par laravel-performance-reviewer (audit du 2026-12-04), non revérifié :
- le poll public et la page de résultats chargent `raw_headers`/`raw_email` (`TestController.php:336,369`) ;
- la liste des comptes charge 30 jours de résultats inutilisés et affiche un total sous « 30 derniers
  jours » (`EmailAccountController.php:21-23,58-59`) ;
- ~75 requêtes par page de la liste des tests (`TestAdminController.php:74,103,249-290`) ;
- `period` non borné, une requête par jour, enregistré comme défaut (`DashboardController.php:21-32,401`) ;
- `laravel.log` lu en entier deux fois (`LogsController.php:25,97`) (PLAUSIBLE) ;
- déjà connus et confirmés : N+1 `DashboardController.php:196`, `:283-285`, `FilterRule` `Cache::flush()`
  (qui efface aussi les verrous `ShouldBeUnique`, PLAUSIBLE), index manquants sur `tests.created_at`.

- Verifier : manuel : reprendre la liste

## T-050 [NORMAL][perf] File de jobs : déduplication inopérante, réservation trop courte, analyses en double

Rapporté par laravel-performance-reviewer (audit du 2026-12-04), non revérifié :
- `OptimizedEmailCheckService.php:801-804` : le `LIKE` de déduplication ne matche jamais (guillemets
  échappés dans le payload JSON, prouvé par l'agent) → `unserialize` de tous les jobs, A(A-1)/2 par cycle ;
  `ShouldBeUnique` fait déjà le travail ;
- `retry_after=90` (`config/queue.php:41`) < `$timeout=120` du job (et `$tries=3` écrase `--tries=1`) ;
- `AnalyzeSendingDomainJob` non unique : jusqu'à 8 analyses identiques par test ;
- porte de 1 min tronquée (`ProcessEmailAddressJob.php:205,213-221`) : intervalles réels ~2× les nominaux ;

- Verifier : `grep -c "'retry_after' => 90" config/queue.php` (> 0 = ouvert pour la 2e puce ; les autres : manuel)

## T-051 [BLOQUANT][base] `db:seed` échoue, et une installation neuve n'a aucun fournisseur

`DatabaseSeeder.php:18,20` appelle `ImapProviderSeeder` et `EmailProviderPatternSeeder`, dont les
modèles n'existent plus : le seed s'arrête, `EmailProviderSeeder` et `FilterRulesSeeder` ne tournent
jamais. Le dump marque comme faites des migrations de données (proton, gmx, limites, pays, rôles) dont
les données n'y sont pas. Relancés, `EmailProviderSeeder` (`updateOrCreate`, `:352`) et
`FilterRulesSeeder` (`:16`) écraseraient les données vivantes (annule 2026_12_03, réactive les règles
désactivées). Revérifié le 2026-12-04 (lecture de `DatabaseSeeder`, modèles absents de `app/Models`).

- Verifier : `grep -cE 'ImapProviderSeeder|EmailProviderPatternSeeder' database/seeders/DatabaseSeeder.php` (> 0 = ouvert)

## T-052 [NORMAL][base] Migrations : table `false`, chaîne de rollback cassée, `env()` dans une migration

Rapporté par laravel-best-practices (audit du 2026-12-04), non revérifié :
`2025_08_05_170143_rename_unused_models.php:14` crée une table nommée `false` ;
`2025_08_04_232411…:69` `down()` vise `received_emails` (renommée puis supprimée) ;
`2025_08_04_170000…:48-60` `down()` ne peut rien restaurer (devrait lever) ;
`2026_12_03…:56` `down()` met les instructions gmx/webde à NULL ;
`2025_08_08_update_system_super_admins.php:14` lit `env()`.

- Verifier : manuel : reprendre la liste

## T-053 [NORMAL][code] Code mort qui a l'air vivant

Confirmé par quatre agents (audit du 2026-12-04, références comptées dans app, routes, config, vues,
database, bootstrap) : `OptimizedEmailCheckService.php:86-608,662-758` (~650 lignes, dont un écrivain de
`completed` et la 2e copie de `parseEmailAuthentication`) ; `EmailProcessingOrchestrator` et
`emails:process` (non planifiés) ; `ImapIdleService`, `ImapRealtimeService`, `TestResultProcessor`,
`GmailApiStub` (importent des modèles inexistants) ; `Admin\ImapProviderController` et
`Admin\EmailProviderController` (821 lignes, 17 noms de route inexistants) ; `Admin\LoginController` ;
`Middleware\HandleErrors` ; `TestJob`, `ProcessingMetric` (table absente), `EmailAccountFailure`,
`RateLimit` ; vues `home.blade.php`, `test/create.blade.php` ; `Test::updateProgress` ; le balayage de
timeout du job. Aussi : colonnes fantômes dans `$fillable`/`$casts` (`EmailAccount` `folder_mapping`,
`detected_antispam`…) et routes vers des méthodes absentes (`admin.emails.show`, `show` des ressources
antispam-systems/providers/filter-rules → 500). À supprimer en un commit dédié, après la décision de
T-019. Voir T-015.

- Verifier : `ls app/Services/ImapIdleService.php app/Services/ImapRealtimeService.php app/Services/TestResultProcessor.php app/Services/GmailApiStub.php app/Http/Controllers/Admin/ImapProviderController.php app/Http/Controllers/Admin/EmailProviderController.php 2>/dev/null | wc -l` (> 0 = ouvert)

## T-054 [NORMAL][archi] Un seul propriétaire des statuts et un seul enregistreur des résultats

Synthèse d'architecture-steward (audit du 2026-12-04), non revérifiée :
- `in_progress` n'est jamais posé sur le chemin vivant : le compteur « tests actifs » du tableau de bord
  (`DashboardController.php:356`) reste à 0 ;
- les colonnes d'enrichissement (`spam_scores`, `spam_filters_detected`, `bimi_present`,
  `reverse_dns_valid`, `sending_ip`) ne sont écrites que par l'orchestrateur mort, mais lues par le
  tableau de bord (`:326`) et le score (`ComplianceScoreService.php:71-72`) ;
- le recheck admin fixe un timeout de 30 min en dur (`TestAdminController.php:413`) ;
- le bouton « traiter la queue » lance `/usr/local/bin/php`, absent de cet hôte, et affiche un succès
  (`QueueStatusController.php:77`).
Ordre proposé : (1) supprimer le code mort (T-053, après T-019) ; (2) un service `TestLifecycle` pour
toutes les transitions (T-017) ; (3) un enregistreur unique des résultats (T-015) ; (4) une seule liste
de files et une seule commande de worker (T-021) ; (5) l'analyse d'en-têtes hors de
`EmailAccountController` et la fusion des limiteurs (T-016).

- Verifier : `grep -rn 'updateProgress(' app | grep -vc 'function updateProgress'` (0 = ouvert : personne ne pose `in_progress`)


## T-056 [BLOQUANT][ui] Après chaque expiration CSRF, le visiteur voit la clé brute `messages.verification.session_expired`

`resources/views/test/request-access.blade.php:24` appelle `messages.verification.session_expired` ; la
clé vit sous `my_tests` (`lang/en/messages.php:458`, `lang/fr/messages.php:462`). Toute 419 passe par
`errors/419.blade.php:4` → `/my-tests?expired=1`. Revérifié le 2026-12-04.

- Verifier : `grep -c 'messages.verification.session_expired' resources/views/test/request-access.blade.php` (> 0 = ouvert)

## T-057 [NORMAL][ui] Parcours public en français : validation, pied de page, langue

Rapporté par ui-consistency-reviewer (audit du 2026-12-04), non revérifié :
- pas de `lang/fr/validation.php` : erreurs de validation en anglais (`TestController.php:557,631`) ;
- pied de page public : « Privacy policy » / « Legal notice » et URL anglaises en dur
  (`layouts/public.blade.php:96-97`) ;
- langue en session sous deux clés, `language` et `locale` (`TestController.php:842`, `HomeController`) ;
- `errors/419.blade.php` renvoie toute expiration (admin compris) vers `/my-tests` ;
- champ email sans `<label>` et zone d'erreur sans `role="alert"` (`welcome.blade.php:182,200`) ;
- libellé du bouton d'en-tête en ternaire FR/EN dans le layout (`:67`).

- Verifier : `ls lang/fr/validation.php 2>/dev/null | wc -l` (0 = ouvert pour la première puce ; les autres : manuel)

## T-058 [BLOQUANT][docs] `.env.example` installe MySQL : une installation neuve échoue

`.env.example:10-14` : `DB_CONNECTION=mysql`, port 3306, noms `pipi9999_*`. Sur base vide, `migrate`
cherche `mysql-schema.sql` (absent) puis échoue sur les migrations incrémentales. Le README (`:69-73`)
ne dit pas que le schéma de base se charge depuis `pgsql-schema.sql` sur une base vide, ni que les tests
exigent `inbox_testing`. Complète T-005 (dont la preuve ne lit que le README). Revérifié le 2026-12-04.

- Verifier : `grep -c '^DB_CONNECTION=mysql' .env.example` (1 = ouvert)

## T-059 [NORMAL][docs] Configuration et exploitation mal documentées

Rapporté par documentation-maintainer (audit du 2026-12-04), non revérifié :
- ~30 clés d'environnement lues mais non documentées (`HUBSPOT_*`, `RECAPTCHA_*`, `MICROSOFT_*`,
  `SPAM_ALERT_*`, `STANDALONE_FRAME_ANCESTORS`, `MAILSOAR_EXPERT_URL`, `RESULTS_REVEAL_*`…), avec des
  valeurs par défaut de production en dur (canal Slack, portail HubSpot) ;
- `GMAIL_REDIRECT_URI` vaut par défaut le callback de production (`config/services.php:78`) (PLAUSIBLE) ;
- le README ne documente que `GOOGLE_ALLOWED_EMAILS`, alors que tout compte de `GOOGLE_ALLOWED_DOMAINS`
  (mailsoar.com par défaut) entre dans l'admin ;
- `CALENDLY_URL` et `openCalendly()` n'existent pas (la clé est `MAILSOAR_EXPERT_URL`) ;
- rotation des logs annoncée (`docs/ORCHESTRATOR.md:214`) avec `LOG_CHANNEL=single` ;
- mauvais fichier de log indiqué (`docs/CRON_SETUP.md:52`), chemins `pipi9999`, `--timeout=55` contre
  50, `scripts/deploy_orchestrator.sh` absent, `CHANGELOG.md` arrêté au 2025-01-06.

- Verifier : `grep -c 'CALENDLY_URL' README.md` (> 0 = ouvert pour cette puce ; les autres : manuel)

## T-060 [NORMAL][outillage] Restes du portage AEDA et angles morts de l'outillage

Rapporté par claude-docs-auditor et laravel-security-reviewer (audit du 2026-12-04) ; les défauts graves
de l'outillage ont été corrigés dans le commit `fix(outillage)` du même jour. Reste :
- restes AEDA : `plans/_TEMPLATE.md:37` (BUSINESS_RULES), `scripts/plan-review-route.sh:6` et
  `scripts/todo-ids.mjs:15,186` (`plans/AEDA T-042…`), `.githooks/pre-push:50`
  (`post-commit-doc-review.sh`), `pre-bash-guard.sh` (« AEDA T-289 » dans un message), commit `854bbf97`
  et raison « déploiement Forge » dans `check-commit-dod.sh:29` et `workflows.md:9-10` ;
- `workflows.md:51` dit `queue:restart`, qui ne redémarre pas le démon `emails:watch` (PLAUSIBLE) ;
- `pre-bash-guard.sh` cherche le cache de config dans `$INBOX_ROOT`, pas dans le répertoire où la
  commande de test s'exécute (cas d'une session en worktree qui lance les tests dans `current`) ;
- `.githooks/pre-push:45` masque un échec de `git rev-list` (PLAUSIBLE, aucun déclencheur trouvé).

- Verifier : `grep -rlE 'AEDA T-042|854bbf97|post-commit-doc-review' scripts .githooks plans | wc -l` (> 0 = ouvert)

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

## T-062 [NORMAL][qualité] Constats LOW et NIT de la revue r2 (2026-12-04), non traités

Rapportés par la revue groupée des commits de951c1 à c40b3c9, vérifiés par les agents sur le code
du 2026-12-04 :
- Verrou de code déclenchable par un tiers : 5 mauvais codes / 15 min tiennent la victime hors de
  « mes tests » (`TestController::verifyCode`) ; le verrou devrait se compter par adresse ET par IP.
- Quota contrôlé puis enregistré en deux temps : des créations parallèles le dépassent
  (`TestController::store`, `VerificationRateLimit::record`).
- `hd` comparé au domaine de l'adresse et non à `GOOGLE_ALLOWED_DOMAINS` (domaine secondaire d'un
  même Workspace refusé ; sans effet avec un seul domaine).
- Logique de verrou et `ownsTest()` dans `TestController` plutôt que dans un service.
- Tests faibles : `SafeFetcherTest` (redirection, épinglage non testé hors réseau), reCAPTCHA valide
  (n'affirme pas l'appel à Google), verrou (message et expiration des codes), callbacks OAuth à état
  faux (aucune assertion sur la réponse).
- NIT : `$normalizedEmail` calculé deux fois et replis de quota 10/50 divergents ;
  `TrustedDevice.session_started_at` écrit mais plus lu ; `BimiAnalyzer` instancie `SafeFetcher`.
- Docs : section « Sécurité » du README (sessions en base, soft delete : faux), CHANGELOG sans
  entrée depuis 1.1.1, `CLAUDE.md` (règles de connexion admin), docblocks de `cancel()` et
  `getRemaining()`.
- Export CSV des inscrits : l'adresse qui commence par - + = @ est exportée préfixée d'une apostrophe.
- `layouts/standalone.blade.php` : une origine avec `/` final est écartée sans message.
- `renderTrack()` appelle `ownsTest()` à chaque affichage, même quand l'adresse n'est pas rendue.
- Revue r3 (2026-12-04) : sous-requêtes `LOWER(tests.visitor_email)` de la liste des inscrits sans
  index fonctionnel ; `VerificationRateLimit::record()` non atomique ; message reCAPTCHA en anglais
  en dur ; `btn btn-primary` sur la page de désinscription ; consentements (retirés compris) sans
  durée de conservation ; reprise des consentements : langue `fr` et date de création supposées,
  source différente de celle envoyée à HubSpot ; `gdpr:erase` ne touche pas les compteurs par IP ;
  verrou de code sans plafond sur 24 h ; garde « compte plus large » dupliquée dans
  `AdminUserController` ; closures de redirection (→ `Route::permanentRedirect`) ; `CLAUDE.md` ne dit
  pas comment reporter une migration dans le dump à la main ; CHANGELOG.
- Revues r4-r5 (2026-12-04) : `gdpr:erase` supprime aussi un retrait de consentement (un test non
  vérifié coché ensuite recrée un consentement) ; `jobs`/`failed_jobs` gardent l'adresse du job de
  retrait, rien ne les purge ; un premier consentement peut être enregistré pour l'adresse d'un
  autre (double opt-in ?) ; `HubSpotLeadService::contactIdFor` non testé ; le filet du garde-fou
  refuse aussi `grep`, `gh --body`, `python3 -c` qui citent une commande artisan gardée.

- Verifier : manuel : l'item se ferme quand chaque puce est corrigée ou décidée
