# CLAUDE.md

Guide de Claude Code pour **inbox** (Mailsoar) : l'outil de test de délivrabilité, qui envoie vers un
panel de boîtes de réception et mesure où arrive le message (boîte de réception, spam, onglets),
analyse SPF/DKIM/DMARC et calcule un score. Le test public est intégrable en iframe sur mailsoar.com.

Système de travail supervisé par agents, repris d'AEDA (`/home/forge/local.myaeda.com`) le
2026-12-04 et adapté à inbox.

## ⚠️ Où l'on travaille — à lire avant toute action

- **Ce checkout EST le site de dev en ligne.** `/home/forge/inbox-dev.myaeda.com/current` pointe vers
  cette release (`releases/84827353`) : toute modification est servie immédiatement. Le site de dev
  n'a PAS d'auto-déploiement Forge, et l'utilisateur ne le déploie plus par Forge (décision du
  2026-12-04) : on travaille ici.
- **Pousser sur `main` déploie la PRODUCTION.** Forge y crée une release, lance les migrations en
  attente et met la config en cache (constaté le 2026-12-14 : push à 17:55:47 UTC, release de
  production à 17:56:36). Un push reste la décision de l'utilisateur, et c'est une mise en
  production : le lui dire en le proposant, et relire avant les préconditions de déploiement de
  `todo.md`. Production : `.claude/workflows.md`, section « Déploiement ».
- **URL : https://inbox-dev.myaeda.com**, derrière Cloudflare Access (application « Inbox dev »,
  politique « Mailsoar ») et le tunnel `aeda-dev` ; nginx coupe tout ce qui ne vient pas du tunnel
  (`/etc/nginx/forge-conf/3535238/server/tunnel-only.conf`). `inbox-dev.mailsoar.com` n'est plus servi
  (2026-12-04). Démon `emails:watch` = processus Forge 1274993 ; planificateur = tâche Forge 2241592 :
  après un changement de code chargé par le démon, le redémarrer (voir `.claude/workflows.md`).
- **Le `.env` pointe vers la base VIVANTE `inbox`**, avec l'utilisateur `forge` SUPERUTILISATEUR
  PostgreSQL. Jamais de `migrate:fresh/refresh/reset/rollback`, `db:wipe`, `db:seed`, `schema:dump`
  (la garde Bash les refuse). Les tests tournent UNIQUEMENT sur `inbox_testing` (`phpunit.xml`, et
  `tests/TestCase.php` refuse toute autre base).
- **Jamais de cache de config** (`config:cache`, `optimize`) : un cache de config fait ignorer
  `phpunit.xml` aux tests, qui videraient alors la base vivante (`RefreshDatabase`). La garde refuse
  tout lancement de tests tant que `bootstrap/cache/config.php` existe — `php artisan config:clear` —,
  et tout lancement après un `cd` qu'elle ne sait pas lire (`cd "$X"`, `cd $(…)`, `cd -`) : écrire le chemin.
  Limite : un lanceur d'un autre checkout dont le chemin, entre guillemets, contient une espace
  n'est pas vérifié (voir le bloc des lancements de tests de `.claude/hooks/pre-bash-guard.sh`) ;
  écrire ces chemins sans espace.
- **Le schéma de base n'est pas dans les migrations** : les tables d'origine ont été créées hors
  migrations. Une base vide se monte depuis `database/schema/pgsql-schema.sql` (chargé par Laravel
  seulement si AUCUNE migration n'a tourné). Toute nouvelle migration doit être compatible PostgreSQL
  (pas de `->after()` MySQL qui compte) et son `down()` doit réellement défaire son `up()`.
  Le dump se tient à jour **à la main** (`schema:dump` est interdit sur la base vivante) : dans le
  même commit que la migration, y reporter son DDL (tables, colonnes, index, contraintes, au format
  de `pg_dump` déjà présent), sa ligne dans `migrations` (id suivant, lot suivant) et le `setval` de
  `migrations_id_seq`. La suite de tests charge ce dump : une erreur s'y voit tout de suite.
- **Checkout partagé** : d'autres sessions peuvent travailler dans ce même arbre. Jamais de
  `git checkout/switch/restore`, `reset --hard`, `clean -f`, ni de `git stash` nu ; indexer par
  CHEMIN explicite (`git add <chemins>`, jamais `git add -A` : `storage/` est un lien symbolique Forge
  et apparaît comme modifié).

## Stack

Laravel 10, PHP 8.5, PostgreSQL. Pages publiques et iframe : Blade + Tailwind (Vite) ; admin :
Bootstrap 5 et Font Awesome par CDN. Boîtes du panel : IMAP (`webklex/laravel-imap`, Outlook en
IMAP XOAUTH2), API REST Gmail par le client HTTP de Laravel ; `microsoft/microsoft-graph` est installé mais
inutilisé (2026-12-04). Connexion admin : Google OAuth seul (Socialite). Refusée si le domaine de l'adresse ou le
domaine Workspace (`hd`) n'est pas dans `services.google.allowed_domains`, ou si Google n'a pas
vérifié l'adresse ; un compte `admin_users` désactivé n'est jamais réactivé par la connexion (sauf
super-admin système) ; une première connexion crée un compte actif au rôle `viewer`.
`services.google.allowed_emails` (`GOOGLE_ALLOWED_EMAILS`) est la liste des **super-admins
système** (`AdminUser::isSystemSuperAdmin`) : rôle `super_admin` et compte réactivé à chaque
connexion ; une adresse ajoutée là devient super-admin. HubSpot, alertes Slack.
Files : driver `database` ; démon `emails:watch`, planificateur en secours toutes les 5 minutes.
Langues : `lang/en`, `lang/fr`. Docs : `docs/CRON_SETUP.md`, `README.md`.

## Flux de développement (supervisé par agents)

Toute nouvelle tâche, dans cet ordre :
1. **Questions de cadrage** à l'utilisateur (AskUserQuestion, 2 à 4 options concrètes). Ne jamais
   deviner une règle métier : sources de vérité = le code, `docs/`, `todo.md` — sinon demander.
2. **`feature-challenger`** sur la demande (GO / RESHAPE / DROP + questions).
3. **Mode plan**, le plan au format `plans/_TEMPLATE.md` (frontmatter `todo: T-NNN` ; sections
   Contexte · Challenge · Fichiers prévus · Verdict architecture-steward · Représentation (tests
   d'abord) · Définition de fini · Vérification), revu par **`architecture-steward`**
   (REFACTOR-FIRST / FEATURE-ON-CANONICAL-PATH / FEATURE-OK) et par les agents que liste
   `scripts/plan-review-route.sh <plan>`. **Refactor d'abord** : une logique qui existe ailleurs est
   factorisée avant la fonctionnalité.
4. **Après approbation** : copier le plan en `plans/T-NNN-slug.md` (`status: approved`, corps
   inchangé), le lier depuis son item de `todo.md` sur une ligne à lui (`→ plans/T-NNN-slug.md`),
   committer le plan SEUL. Ensuite seulement, le code — le verrou de plan avertit (refuse à partir de
   `PLAN_LOCK_ENFORCE_FROM`) tant que le plan n'est pas OUVERT.
5. **Tests d'abord** (rouge prouvé sur l'ancien code), puis le code, en **conditions réelles**.
6. **Commits** avec les trailers `Todo: T-NNN|n/a: <raison>` et `Tests: <chemin>|n/a: <raison>` dans
   le dernier paragraphe, avec `Co-Authored-By`. Lancer les agents que la directive post-commit liste,
   les enregistrer dans le registre de revue **avec leurs rapports**, et donner un statut à chaque
   constat bloquant (ci-dessous).
7. **Fini** = le commit qui termine la tâche SUPPRIME l'item de `todo.md` et le plan.

Rien n'est reporté « à plus tard » hors de `todo.md` : ce qui est trouvé y entre comme item `T-NNN`.
Commits, push, déploiement : `.claude/workflows.md`. Tests : `.claude/testing.md`.

**Modèle de menace de toutes les gardes : les ERREURS, pas la malveillance.** Elles rattrapent une
étape oubliée, une habitude, une règle mal lue. Un agent a les mêmes droits que les hooks : les
gardes ne prétendent pas le contraire, et les revues ne rouvrent pas ce point.

## Agents de revue

| Agent | Rôle | Quand |
|-------|------|-------|
| `feature-challenger` | Conteste la DEMANDE : GO / RESHAPE / DROP + questions | Avant tout plan |
| `architecture-steward` | Où le changement doit vivre : REFACTOR-FIRST / FEATURE-ON-CANONICAL-PATH / FEATURE-OK | Sur chaque plan |
| `laravel-security-reviewer` | Sécurité : auth admin, appareils de confiance, codes de vérification, pages publiques et iframe, jetons OAuth, **l'outillage** | Tout code PHP ; hooks et scripts ; dépendances |
| `gdpr-compliance-reviewer` | Données personnelles : adresses, contenus reçus, consentement marketing, HubSpot, rétention, logs | Modèles et services concernés, migrations |
| `laravel-best-practices` | Conventions Laravel 10, Eloquent, migrations PostgreSQL et dump de schéma, tests | Contrôleurs, modèles, services, migrations, tests |
| `laravel-performance-reviewer` | Requêtes, N+1, index, jobs, planificateur, débit du relevé des boîtes | Jobs, commandes, tableaux de bord, requêtes |
| `mailbox-integration-reviewer` | IMAP (Outlook en XOAUTH2), API Gmail, renouvellement OAuth, limites et backoff, dossiers | Services et commandes de boîtes |
| `business-rules-scope-reviewer` | Règles de délivrabilité : cycle de vie des tests, placement, antispam, filtres, SPF/DKIM/DMARC, scores, alertes ; le backlog | Logique métier, seuils, `todo.md` |
| `ui-consistency-reviewer` | Vues Blade, Tailwind, layouts, intégration iframe, parité FR/EN | Vues, `lang/`, CSS |
| `documentation-maintainer` | PHPDoc, `docs/`, README, CHANGELOG | Tout code PHP, docs |
| `claude-docs-auditor` | `CLAUDE.md` et `.claude/` confrontés au code et à l'outillage | Docs exécutées, config, outillage |

Lancement par nom via l'outil **Agent** (un agent créé ou modifié n'est lu qu'au démarrage de
session). Donner à chaque agent la question précise de SA lane — un « revois ça » générique obtient
une réponse générique. **Les faits projet écrits dans un agent dérivent** : un constat qui repose
sur l'un d'eux est une affirmation à vérifier.

**Un seul contrat de revue** : `.claude/review-contract.md`, recopié dans chaque agent entre
`<!-- review-contract:begin/end -->` par `node scripts/sync-review-contract.mjs` (`--check` tourne au
pre-push). Ne jamais éditer le bloc dans un agent : éditer la source et synchroniser. Il fixe : lecture
seule, vérifier avant de signaler, pas d'éloges, l'échelle `CRITICAL`/`HIGH`/`MEDIUM`/`LOW`/`NIT`, les
lanes, les modes PLAN REVIEW et AUDIT, et UN bloc `json` final (un tableau, un objet par constat).

## Hooks Claude Code et hooks git

Configurés dans `.claude/settings.json` et `.githooks/` (`core.hooksPath` = chemin ABSOLU de
`.githooks` de ce checkout ; à refaire par l'utilisateur si le checkout change :
`git config core.hooksPath "$PWD/.githooks"` — la garde refuse que Claude le modifie). Journal :
`.claude/state/hooks-AAAA-MM-JJ.log` (14 jours). Tests : `bash scripts/test-hooks.sh`.

| Hook | Déclencheur | Comportement |
|------|-------------|--------------|
| `pre-bash-record-head.sh` | chaque Bash (Pre) | Mémorise HEAD et l'empreinte des fichiers modifiés |
| `pre-bash-guard.sh` | chaque Bash (Pre), **bloquant** | Refuse `migrate:fresh/refresh/reset/rollback`, `db:wipe`, `db:seed`, `schema:dump`, `config:cache`, `optimize` (abréviations Symfony comprises), `git checkout/switch/restore`, `reset --hard`, `clean -f`. Contournement : `INBOX_GUARD_BYPASS="<raison>" <commande>` (journalisé). **Sans contournement** : couper les hooks git (`--no-verify`, `commit -n`, `core.hooksPath`) et lancer les tests avec une config en cache |
| `session-start-reminders.sh` | début de session | Signale : hooks git non branchés, checkout qui n'est plus celui servi, config en cache, audit complet dû (30 jours) |
| `post-commit-review.sh` | chaque Bash (Post) | Si HEAD a bougé : route chaque nouveau commit (`lib/route-agents.sh`), ouvre son entrée du registre, dit quels agents lancer |
| `post-bash-tree-check.sh` | chaque Bash (Post) | Alerte (sans bloquer) sur des fichiers écrits par Bash sans plan ouvert / hors plan |
| `plan-exit-check.sh` | ExitPlanMode (Pre) | Refuse un plan auquel manque une section de `plans/_TEMPLATE.md` |
| `plan-approved.sh` | ExitPlanMode (Post) | Enregistre l'empreinte du plan approuvé pour la session |
| `pre-edit-plan-lock.sh` | Edit/Write (Pre) | Pas de code sans plan OUVERT de la session ; alerte hors « Fichiers prévus ». Contournement : `scripts/plan-bypass.sh "<raison>" <session_id>` (2 h, journalisé) |
| `.githooks/pre-commit` | `git commit` | Un test indexé doit étendre `Tests\TestCase` ; Pint sur les fichiers PHP indexés |
| `.githooks/commit-msg` | `git commit` | `scripts/check-commit-dod.sh` : trailers `Todo:`/`Tests:` ; `$NOM` refusé dans le sujet |
| `.githooks/pre-push` | `git push` | Chaque commit nouveau pour le remote est revu (`complete`/`waived`, aucun constat bloquant sans statut) ; contrat synchronisé ; tests des hooks si l'outillage change ; `composer audit`/`npm audit` si un lock change ; suite de tests complète |

**Avertir, puis bloquer** : le verrou de plan, les trailers, Pint et la suite rouge AVERTISSENT
jusqu'aux dates de `.claude/guards.conf` (2026-12-11), puis refusent. La garde Bash, le contrôle du
sujet de commit et la barrière de revue du pre-push bloquent dès maintenant.

### Revue post-commit et registre de revue

1. Quand la directive `<post-commit-review>` apparaît, lancer TOUS les agents listés en parallèle
   (outil Agent), chacun avec le SHA et une question dans sa lane. La liste est un **plancher** :
   ajouter tout agent que le changement appelle. Table de routage : `.claude/hooks/lib/route-agents.sh`.
2. Enregistrer chaque résultat **avec le rapport de l'agent** (copié tel quel dans un fichier) :
   `scripts/review-registry.sh record <sha> <agent> <n_constats> "<ce qui a été fait>" --findings-file <rapport>`.
   Le rapport est obligatoire, constats ou non (une revue propre = un tableau json vide).
3. Donner un statut à chaque constat dont la sévérité n'est pas exactement `MEDIUM`, `LOW` ou `NIT` :
   `scripts/review-registry.sh handle <sha> <agent> <index> <statut>` avec
   `fixed:<sha>` (un commit de correction déjà fait, descendant du commit revu) ·
   `todo:T-NNN` (un item vivant de `todo.md`) ·
   `rejected:false-positive:<fichier>:<ligne>` · `rejected:duplicate:<agent>` ·
   `rejected:out-of-scope:<raison de 10 caractères ou plus>` — un `CRITICAL` ne se rejette jamais.
   Puis `scripts/review-registry.sh complete <sha>` — ou `waive <sha> "<raison>"` pour un commit qui
   n'avait besoin d'aucune revue. État : `scripts/review-registry.sh status origin/main..HEAD`.
4. Faire une synthèse, du plus grave au moins grave ; les constats sont des affirmations — les
   vérifier avant d'agir.

Le registre (`.claude/reviews/<sha>.json`) est local et ignoré par git ; il ne remplace pas l'accord
de l'utilisateur pour chaque push.

## Audit complet

Tous les 30 jours (le rappel de début de session le propose) : `/audit`
(`.claude/commands/audit.md`), toutes les lanes sur tout le dépôt, par tranches.
