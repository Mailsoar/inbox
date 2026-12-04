# TODO — chantiers ouverts

> Prochain ID : T-061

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

## T-001 [BLOQUANT][tests] La suite de tests est rouge : 14 échecs sur 19

Constaté le 2026-12-04 à la mise en place de la base `inbox_testing` : tests obsolètes par rapport au
schéma et au code (`QueryException` dans `RateLimitTest`, `BadMethodCallException` dans
`EmailProviderTest`, redirections 302 dans `AdminAuthTest` et `ExampleTest`). Le pre-push la fait
tourner et la refusera rouge à partir de `SUITE_ENFORCE_FROM` (`.claude/guards.conf`, 2026-12-11).

Caractérisé par l'audit du 2026-12-04 : 13 échecs viennent de tests obsolètes (colonne `type` devenue
`provider_type`, `EmailProvider::patterns()` supprimé, `RateLimit` devenu alias de
`VerificationRateLimit`, préfixe `MS-`, `isTimedOut()` lit `timeout_at`) ; 1 est un vrai défaut
(`AdminAuthTest::test_inactive_admin_cannot_access_dashboard`, voir T-010).

- Verifier : manuel : `php artisan test` (après `php artisan config:clear` si `bootstrap/cache/config.php` existe) ; ouvert tant que « failed » apparaît. Un agent d'audit ne peut pas la lancer (écriture).

## T-002 [NORMAL][code] Formater tout le code avec Pint en un commit dédié

Le 2026-12-04, `vendor/bin/pint --test app` échouait sur la quasi-totalité des fichiers PHP. Le
pre-commit n'avertit que jusqu'à `PINT_ENFORCE_FROM` (2026-12-11) : passé cette date, le premier
commit qui touche un fichier le reformaterait en entier et noierait le vrai changement. À faire en
UN commit de formatage seul (`vendor/bin/pint`), sans aucun autre changement, avant cette date.

- Verifier : `vendor/bin/pint --test >/dev/null 2>&1; echo $?` (1 = ouvert)

## T-003 [BLOQUANT][sécurité] Jeton GitHub en clair dans l'URL du remote `origin`

Constaté le 2026-12-04 : `.git/config` de chaque release porte une URL
`https://oauth2:<jeton>@github.com/Mailsoar/inbox.git` (jeton OAuth GitHub en clair, lisible par tout
processus de l'utilisateur forge et recopié à chaque release Forge). Décision à prendre avec
l'utilisateur : clé de déploiement SSH ou credential helper, puis révocation du jeton.

- Verifier : `git remote get-url origin | grep -c 'oauth2:'` (1 = ouvert ; la commande n'affiche pas le jeton)

## T-004 [NORMAL][config] `APP_ENV=production` sur le site de dev

Constaté le 2026-12-04 dans `/home/forge/inbox-dev.mailsoar.com/.env` (partagé par toutes les
releases). Effets : `migrate` exige `--force`, pas de mode debug, comportements « production » des
paquets. À décider avec l'utilisateur : volontaire (dev au plus près de la prod) ou à passer en `local`.

- Verifier : `grep -c '^APP_ENV=production' /home/forge/inbox-dev.mailsoar.com/.env` (1 = ouvert tant que non décidé)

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

## T-007 [BLOQUANT][sécurité] Callbacks OAuth Gmail/Microsoft sans authentification ni contrôle d'état

`routes/web.php:121` et `:130` : `oauth/gmail/callback` et `oauth/microsoft/callback` n'ont pas le
middleware `admin.auth` (seul `connect` l'a), et `OAuthController` utilise Socialite en `stateless()`
sans vérifier d'état. N'importe qui peut donc mener un flux OAuth jusqu'au callback et créer ou
écraser un `EmailAccount` (jetons compris). Le callback journalise aussi `request->all()` et
`session()->all()` (`OAuthController.php:50-55`). Vérifié le 2026-12-04 (lecture du code).

- Verifier : `php artisan route:list --json | jq '[.[] | select(.uri|test("^oauth/(gmail|microsoft)/callback")) | select(.middleware|index("admin.auth")|not)] | length'` (> 0 = ouvert ; preuve par nom de route, corrigée par l'audit du 2026-12-04)

## T-008 [BLOQUANT][sécurité] Code de vérification à 6 chiffres sans limite d'essais

`/my-tests/verify` (`routes/web.php:56`, `TestController::verifyCode`) n'a ni `throttle` ni compteur
d'essais, pour un code valable une heure : il se devine par force brute. Le code soumis est en outre
journalisé en clair (`TestController.php:636-640`). Vérifié le 2026-12-04 (lecture du code).

- Verifier : `grep -c 'throttle' routes/web.php` (0 = ouvert)

## T-009 [BLOQUANT][sécurité] reCAPTCHA de `POST /test` contourné en omettant le champ

`TestController.php:88-100` : la vérification ne s'exécute que si `g-recaptcha-response` est présent ;
une requête sans le champ crée le test sans aucun contrôle. Vérifié le 2026-12-04 (lecture du code).

- Verifier : `grep -cF 'if ($recaptchaToken)' app/Http/Controllers/TestController.php` (1 = ouvert ; sans `-F`, GNU grep ne trouvait rien et la preuve lisait « fermé » — corrigée par l'audit du 2026-12-04)

## T-010 [BLOQUANT][sécurité] Un admin désactivé se réactive en se reconnectant

`GoogleAuthController.php:60-68` remet `is_active => true` à chaque connexion Google, et
`AdminAuthenticate` ne vérifie pas `is_active` (une session « se souvenir de moi » survit à la
désactivation). Vérifié le 2026-12-04 (lecture du code). L'audit du 2026-12-04 l'a prouvé : sur
`inbox_testing`, `AdminAuthTest::test_inactive_admin_cannot_access_dashboard` reçoit 200 sur `/admin`
(`AdminAuthenticate.php:20` ne teste que `check()`).

- Verifier : `grep -c "'is_active' => true" app/Http/Controllers/Auth/GoogleAuthController.php` (1 = ouvert)

## T-011 [BLOQUANT][sécurité] SSRF via les URL BIMI lues dans le DNS

`app/Services/DomainAuthentication/BimiAnalyzer.php:279-300` récupère les URL `l=`/`a=` d'un
enregistrement DNS contrôlé par le testeur, avec redirections, après un simple contrôle du préfixe
`https://`. Confirmé par l'audit du 2026-12-04 (laravel-security-reviewer) : jusqu'à 3 redirections
(Guzzle suit https→http), aucun filtre d'IP privée/loopback/link-local, et le plafond de taille
(`:296`) ne s'applique qu'après lecture complète du corps. Oracle d'accessibilité via
`bimi_logo_unreachable`. Non revérifié par moi.

- Verifier : `grep -n "https://" app/Services/DomainAuthentication/BimiAnalyzer.php` (manuel : lire 279-300 et chercher un filtre d'IP privées)

## T-012 [NORMAL][rgpd] Données personnelles dans `laravel.log`, sans rotation, lisibles par le rôle admin

Adresses, IP et codes de vérification journalisés ; un seul fichier jamais purgé, affiché par
`Admin/LogsController.php:14` (permission `view_logs`). Rapporté par l'agent de revue sécurité le
2026-12-04, non revérifié.

- Verifier : `grep -cF "'code' => \$request->input('code')" app/Http/Controllers/TestController.php` (> 0 = ouvert ; `-F` : sans lui le motif ne trouvait rien, corrigé par l'audit du 2026-12-04)

## T-013 [NORMAL][rgpd] Preuve de consentement marketing supprimée après 7 jours, pas de désinscription

La liste des consentements (`Admin/NewsletterSubscriberController.php`) est bâtie sur les lignes
`tests`, que `tests:clean` supprime après `TEST_RETENTION_DAYS` (7 par défaut) ; le texte promet
« Désinscription à tout moment » (`lang/fr/messages.php:20`) sans chemin de désinscription. Rapporté
par l'agent RGPD le 2026-12-04, non revérifié.

- Verifier : `grep -rci 'unsubscribe\|desinscri\|désinscri' routes/ app/Http/Controllers/ | grep -v ':0' | wc -l` (0 = ouvert)

## T-014 [NORMAL][code] Route `admin/email-accounts/oauth/{provider}` vers des noms de route inexistants

La closure de `routes/web.php` redirige vers `route('oauth.gmail')` / `route('oauth.microsoft')`, alors
que les noms réels sont `oauth.*.connect` : la route lève une exception. Rapporté par l'agent RGPD le
2026-12-04, non revérifié.

- Verifier : `grep -c "route('oauth.gmail')" routes/web.php` (> 0 = ouvert)

## T-015 [NORMAL][architecture] Quatre copies de `determinePlacement`, deux de `parseEmailAuthentication`

`EmailProcessingOrchestrator.php:305`, `GenericImapService.php:166`, `ImapRealtimeService.php:318`,
`ImapIdleService.php:408` ; `parseEmailAuthentication` dans `ProcessEmailAddressJob.php:384` et
`OptimizedEmailCheckService.php:662`, qui divergent (contrôle SPF). Rapporté par l'agent
architecture-steward le 2026-12-04, non revérifié.

- Verifier : `grep -rl 'function determinePlacement' app | wc -l` (> 1 = ouvert)

## T-016 [NORMAL][métier] Deux limiteurs écrivent la même table `verification_rate_limits` avec des seuils différents

Modèle `VerificationRateLimit` (50/100, `config/mailsoar.php:9-10` « Increased for testing », laisse
passer sur exception) et service `VerificationRateLimiter` (3/5 sur 24 h glissantes). Rapporté par
l'agent règles métier le 2026-12-04, non revérifié.

- Verifier : `ls app/Models/VerificationRateLimit.php app/Services/VerificationRateLimiter.php 2>/dev/null | wc -l` (2 = ouvert ; l'ancienne preuve lisait déjà « fermé », corrigée par l'audit du 2026-12-04)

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

## T-022 [BLOQUANT][sécurité] N'importe quel client choisit l'IP que voit l'application

`app/Http/Middleware/TrustProxies.php:16` fait confiance à `'*'` alors que nginx réécrit déjà
`REMOTE_ADDR` depuis `CF-Connecting-IP` (`/etc/nginx/conf.d/cloudflare.conf`) : Laravel prend le vrai
client pour un proxy et croit son `X-Forwarded-For`. Reproduit par l'agent (REMOTE_ADDR=203.0.113.9 +
XFF `6.6.6.6, 203.0.113.9` → `ip()=6.6.6.6`). Contourne la liste de blocage IP, la limite quotidienne
par IP, la limite des codes par IP, le bras IP du contrôle d'annulation, et fausse `visitor_ip`.
Revérifié le 2026-12-04 (lecture du middleware et de la conf nginx). Correctif : `$proxies = null`.

- Verifier : `grep -c "proxies = '\*'" app/Http/Middleware/TrustProxies.php` (1 = ouvert)

## T-023 [BLOQUANT][sécurité] Mot de passe IMAP des boîtes du panel journalisé en clair

`Admin/EmailAccountController.php:98-99` (INFO, à chaque création) et `:125-128` (ERROR, à chaque échec
de validation — écrit même avec `LOG_LEVEL=error`) journalisent `$request->all()`, mot de passe
compris ; tout rôle `admin` le lit via `/admin/logs`. Revérifié le 2026-12-04 (lecture du code). Aucune
ligne de ce type dans le journal du jour.

- Verifier : `grep -c '\$request->all()' app/Http/Controllers/Admin/EmailAccountController.php` (> 0 = ouvert)

## T-024 [BLOQUANT][sécurité] Un « viewer » peut modifier les boîtes du panel, les règles de filtrage et l'antispam

Toute première connexion Google du domaine autorisé reçoit `viewer` (`GoogleAuthController.php:77-78`)
et ces routes n'ont aucune permission : test, `update-password`, `toggle-status`, `configure-antispam`
(POST), `analyze-folder` (`routes/web.php:198-220`), `filter-rules` et `antispam-systems` (`:239-242`,
`:313-318`). Un viewer peut casser le relevé d'une boîte, fausser le classement inbox/spam, ou couper la
liste de blocage qui protège `POST /test`. Revérifié le 2026-12-04 (`route:list` : 22 routes sans
permission).

- Verifier : `php artisan route:list --json | jq '[.[] | select(.uri|test("update-password|toggle-status|configure-antispam|analyze-folder|filter-rules|antispam-systems")) | select(.middleware|map(test("permission"))|any|not)] | length'` (> 0 = ouvert)

## T-025 [NORMAL][sécurité] `manage_admins` permet de se donner `super_admin`

`Admin/AdminUserController.php:97` : un non-super-admin muni de la permission `manage_admins` peut
fixer n'importe quel rôle, `super_admin` compris, à lui-même ou à un autre. Rapporté par
laravel-security-reviewer (audit du 2026-12-04), non revérifié.

- Verifier : manuel : lire `AdminUserController::update` et chercher une restriction à `isSuperAdmin()` avant d'accepter `role=super_admin`

## T-026 [BLOQUANT][sécurité] Session « mes tests » : l'expiration de 12 h ne se produit jamais, la révocation d'un appareil non plus

- `TestController.php:933` et `:941` : `$verifiedAt->addHours(12)` modifie le Carbon stocké en session,
  qui avance de 12 h à chaque contrôle (revérifié le 2026-12-04 par lecture ; reproduit par l'agent).
- `:952` : un jeton `trusted_device_…` est accepté sans vérifier que l'appareil existe encore ; un
  cookie volé garde l'accès après révocation (rapporté, non revérifié).
- Pas de `session()->regenerate()` après vérification du code (`:668`) ni restauration (`:900`).
- Le minuteur JS de `my-tests.blade.php:180-200` compte 12 h depuis `verified_at` et renvoie vers
  `request-access`, qui renvoie vers `my-tests` si authentifié (`:552-553`) : boucle de redirection
  rapportée par business-rules-scope-reviewer, non reproduite (le défaut ci-dessus la masque peut-être).

- Verifier : `grep -c 'verifiedAt->addHours(12)' app/Http/Controllers/TestController.php` (> 0 = ouvert)

## T-027 [BLOQUANT][rgpd] L'adresse du testeur est publiée sur la page publique du test, et suffit à l'annuler

`resources/views/test/track.blade.php:250` met `visitor_email` dans le source de `/MS-xxxxxx` (et
`/standalone/…`) sans contrôle de propriété ; l'ID est fait pour être collé dans la campagne, donc lu
par de vrais destinataires. `POST /test/{id}/cancel` accepte cette même adresse (ou la même IP, voir
T-022) comme preuve de propriété (`TestController.php:513`). Revérifié le 2026-12-04 (ligne 250).

- Verifier : `grep -c 'visitor_email' resources/views/test/track.blade.php` (> 0 = ouvert)

## T-028 [NORMAL][métier] L'annulation publique n'a pas de garde de statut

`TestController.php:525` passe un test `completed`/`timeout` à `cancelled` après ses résultats et son
alerte ; le tableau de bord le compte alors en échec (`DashboardController.php:171`), et
`FixTestStatus --test-id` écrase `cancelled` (`FixTestStatus.php:24-25,63-72`). L'annulation admin a
la garde (`TestAdminController.php:434`). Rapporté par deux agents (audit du 2026-12-04), non revérifié.

- Verifier : manuel : lire `TestController::cancel` et chercher un contrôle `pending`/`in_progress`

## T-029 [NORMAL][sécurité] Point SSE public `/test/{id}/stream` inutilisé, qui bloque un worker PHP

`routes/web.php:49`, `TestController.php:442-490` : aucun appel côté front ; la boucle ne s'arrête pas
seule pour un test `timeout`/`cancelled`/`in_progress` hors délai et tient un worker jusqu'à
`request_terminate_timeout=60` ; `pm.max_children=20` → une vingtaine de GET simultanés rendent le site
indisponible. Rapporté par laravel-performance-reviewer (audit du 2026-12-04), non revérifié.

- Verifier : `grep -c "/stream" routes/web.php` (> 0 = ouvert)

## T-030 [NORMAL][sécurité] Durcissements de moindre gravité relevés par l'audit du 2026-12-04

Rapportés par les agents, non revérifiés :
- `QueueStatusController.php:103` : `{id}` interpolé dans `exec()` (protégé seulement par la recherche
  bigint préalable) ; `:206` `unserialize` sans `allowed_classes`.
- `AntispamSystemController.php:161-164` : motif regex non échappé (ReDoS), accessible à un viewer.
- `NewsletterSubscriberController.php:30-36` : injection de formule CSV possible (PLAUSIBLE).
- `TestController.php:262` : `$e->getMessage()` renvoyé au visiteur anonyme.
- `VerificationRateLimit.php:75-80` : la limite de création laisse passer sur exception.
- `Admin/LoginController.php:33` (mort) : connexion sans mot de passe pour les super-admins si routé.
- `GoogleAuthController.php:42` : ni `email_verified` ni `hd` vérifiés (PLAUSIBLE).
- `SESSION_SECURE_COOKIE` absent du `.env`.
- XSS latentes : `test/trusted-devices.blade.php:52` (valeur dans `onclick`),
  `admin/partials/confirm-modal.blade.php:56` (`innerHTML`), `admin/email-accounts/create.blade.php:389`
  (`{!! toJson() !!}` dans `<script>`), `data.message` en `innerHTML` (`email-accounts/edit.blade.php:573`).
- `layouts/standalone.blade.php:46` : une origine joker dans `STANDALONE_FRAME_ANCESTORS` casse
  `postMessage` en silence.

- Verifier : manuel : reprendre la liste ; l'item se ferme quand chaque puce est corrigée ou rejetée avec sa raison

## T-031 [BLOQUANT][rgpd] Supprimer un test laisse ses emails reçus en base pour toujours

`Admin/TestAdminController.php:356` ne fait que `$test->delete()` ; `test_results` n'a pas de clé
étrangère vers `tests` et `Test` n'a pas de hook `deleting` : `raw_email`, `raw_headers`, `from_email`,
`subject`, `body_preview` restent orphelins, et `tests:clean` (qui sélectionne par `tests.id`) ne les
rattrape jamais. C'est le seul chemin d'effacement. Revérifié le 2026-12-04 (aucune `FOREIGN KEY
(test_id)` sur `test_results` dans le dump).

- Verifier : `grep -A2 'ALTER TABLE ONLY public.test_results' database/schema/pgsql-schema.sql | grep -c 'FOREIGN KEY (test_id)'` (0 = ouvert)

## T-032 [NORMAL][rgpd] Tables de données personnelles jamais purgées, pas d'effacement par adresse

`user_preferences` (une ligne email+langue à chaque demande de code, `TestController.php:604`),
`email_verifications` (email, code, IP), `trusted_devices`, `verification_rate_limits` (une ligne par
email/IP et par jour) : aucune commande de `app/Console` ne les purge. Aucun chemin « tout effacer pour
cette adresse », copies HubSpot et Slack comprises. Rapporté par gdpr-compliance-reviewer et
business-rules-scope-reviewer (audit du 2026-12-04), non revérifié.

- Verifier : `grep -rlE 'UserPreference|EmailVerification|TrustedDevice|VerificationRateLimit' app/Console | wc -l` (0 = ouvert)

## T-033 [NORMAL][rgpd] Opposition, copies HubSpot/Slack et journaux : écarts relevés par l'audit du 2026-12-04

Rapportés par gdpr-compliance-reviewer et d'autres lanes, non revérifiés :
- `lang/fr/messages.php:15` promet un droit d'opposition au contact commercial ; rien ne l'enregistre et
  chaque alerte crée ou met à jour le lead HubSpot (`HubSpotLeadService.php:111-126,151-153`) (PLAUSIBLE).
- La fiche HubSpot garde taux de spam, score, domaine et URL au-delà de la rétention de 7 jours, sans
  mention dans les textes (`HubSpotLeadService.php:97-106`) (PLAUSIBLE).
- Adresse du testeur en clair dans Slack (`SpamAlertService.php:275,279`).
- Sujets des emails reçus journalisés en info (`OptimizedEmailCheckService.php:223,427,468`).
- Texte de consentement lu au moment de la synchro HubSpot, pas au moment du consentement
  (`HubSpotLeadService.php:140`).
- Adresses nominatives : deux adresses de salariés en exemple dans `.env.example:74` ; une boîte
  personnelle en dur dans un `error_log` (`GmailService.php:141-143`) ; `GenericImapService.php:541-548`
  journalise tout `imap_settings`.
- `TestController.php:81-83` journalise l'adresse du visiteur à chaque création.

- Verifier : manuel : reprendre la liste ; l'item se ferme quand chaque puce est corrigée ou décidée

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

## T-035 [BLOQUANT][métier] La limite quotidienne par adresse se contourne avec des alias

`TestController.php:125` vérifie l'adresse normalisée, `:184` incrémente l'adresse brute
(`checkAndIncrement('email', $email)`) : `a+1@x.com`, `a+2@x.com`, `A@x.com` ont chacun un quota neuf.
Avec T-009 et T-022, la création de tests n'a plus aucune limite et vide les boîtes du panel. Revérifié
le 2026-12-04 (ligne 184). Le quota est aussi consommé avant le contrôle IP et avant la création
réussie (`:184-232`), et l'heure de remise à zéro de « mes tests » vient d'une ligne arbitraire
(`:777-779`).

- Verifier : `grep -cF "checkAndIncrement('email', \$email)" app/Http/Controllers/TestController.php` (> 0 = ouvert)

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
- `tests:clean` met tous les IDs expirés dans un seul `whereIn` (> 65 535 → échec chaque nuit).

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

## T-055 [BLOQUANT][exploitation] Ni démon `emails:watch` ni planificateur trouvés pour inbox-dev sur l'hôte

Le 2026-12-04 : aucun fichier de `/etc/supervisor/conf.d/` ne mentionne inbox, et la crontab de `forge`
n'a pas de `schedule:run` pour inbox. Si c'est exact, le site de dev ne relève aucun email et rien ne
draine `alerts` ni `domain-analysis` (T-021). À confirmer dans le panneau Forge (démons, planificateur).
Revérifié le 2026-12-04 sur l'hôte.

- Verifier : `grep -l 'inbox-dev' /etc/supervisor/conf.d/*.conf 2>/dev/null | wc -l` (0 = ouvert)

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
