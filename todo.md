# TODO — chantiers ouverts

> Prochain ID : T-022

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

- Verifier : `php artisan config:clear && php artisan test 2>&1 | grep -E '^ +Tests:'` (ouvert tant que « failed » apparaît)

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

- Verifier : `sed -n 121,131p routes/web.php | grep -c 'callback'` puis `grep -c "admin.auth" <<<"$(sed -n 121,123p routes/web.php)"` (0 = ouvert)

## T-008 [BLOQUANT][sécurité] Code de vérification à 6 chiffres sans limite d'essais

`/my-tests/verify` (`routes/web.php:56`, `TestController::verifyCode`) n'a ni `throttle` ni compteur
d'essais, pour un code valable une heure : il se devine par force brute. Le code soumis est en outre
journalisé en clair (`TestController.php:636-640`). Vérifié le 2026-12-04 (lecture du code).

- Verifier : `grep -c 'throttle' routes/web.php` (0 = ouvert)

## T-009 [BLOQUANT][sécurité] reCAPTCHA de `POST /test` contourné en omettant le champ

`TestController.php:88-100` : la vérification ne s'exécute que si `g-recaptcha-response` est présent ;
une requête sans le champ crée le test sans aucun contrôle. Vérifié le 2026-12-04 (lecture du code).

- Verifier : `grep -n 'if ($recaptchaToken)' app/Http/Controllers/TestController.php` (une ligne = ouvert)

## T-010 [BLOQUANT][sécurité] Un admin désactivé se réactive en se reconnectant

`GoogleAuthController.php:60-68` remet `is_active => true` à chaque connexion Google, et
`AdminAuthenticate` ne vérifie pas `is_active` (une session « se souvenir de moi » survit à la
désactivation). Vérifié le 2026-12-04 (lecture du code).

- Verifier : `grep -c "'is_active' => true" app/Http/Controllers/Auth/GoogleAuthController.php` (1 = ouvert)

## T-011 [NORMAL][sécurité] SSRF possible via les URL BIMI lues dans le DNS

`app/Services/DomainAuthentication/BimiAnalyzer.php:279-300` récupère les URL `l=`/`a=` d'un
enregistrement DNS contrôlé par le testeur, avec redirections, après un simple contrôle du préfixe
`https://`. Rapporté par l'agent de revue sécurité le 2026-12-04 (PLAUSIBLE), non revérifié.

- Verifier : `grep -n "https://" app/Services/DomainAuthentication/BimiAnalyzer.php` (manuel : lire 279-300 et chercher un filtre d'IP privées)

## T-012 [NORMAL][rgpd] Données personnelles dans `laravel.log`, sans rotation, lisibles par le rôle admin

Adresses, IP et codes de vérification journalisés ; un seul fichier jamais purgé, affiché par
`Admin/LogsController.php:14` (permission `view_logs`). Rapporté par l'agent de revue sécurité le
2026-12-04, non revérifié.

- Verifier : `grep -c "'code' => \$request->input('code')" app/Http/Controllers/TestController.php` (> 0 = ouvert)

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

- Verifier : `grep -rl 'verification_rate_limits' app | wc -l` (> 1 = ouvert)

## T-017 [NORMAL][métier] Le statut `timeout` n'a pas la même définition partout

Les balayages couvrent `pending` et `in_progress` (`OptimizedEmailCheckService.php:640`), mais
`Test::isTimedOut` et `scopeTimedOut` seulement `pending` (`Test.php:103-117`) ; quatre écrivains de
`timeout`, cinq de `completed`. Rapporté par l'agent architecture-steward le 2026-12-04, non revérifié.

- Verifier : `sed -n 100,120p app/Models/Test.php | grep -c in_progress` (0 = ouvert)

## T-018 [NORMAL][docs] Docs obsolètes : commandes IMAP IDLE inexistantes, orchestrateur non planifié

`docs/IMAP_IDLE_SETUP.md:20-30` et `config/supervisor/imap-idle.conf:2` citent `imap:idle-listener` /
`imap:idle-manager`, qui n'existent pas ; `docs/ORCHESTRATOR.md` présente `emails:process` comme
chemin principal alors que `app/Console/Kernel.php` planifie `emails:process-optimized`. Rapporté par
les agents de revue le 2026-12-04, non revérifié.

- Verifier : `php artisan list --raw | grep -c 'imap:idle-manager'` (0 = ouvert tant que la doc le cite)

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
