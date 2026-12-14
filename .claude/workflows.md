# Workflows — commits, push, déploiement

## Commit

1. Indexer par **chemin explicite** : `git add <chemins>`. Jamais `git add -A` / `git add .` : le
   checkout est partagé avec d'autres sessions, et `storage/` (lien symbolique Forge) apparaît comme
   supprimé/non suivi — il ne doit jamais être commité.
2. Message : un sujet court à l'impératif (`feat:`, `fix:`, `docs:`, `chore:`, `test:` + portée
   facultative), **sans `$NOM`** ni apostrophe (le sujet est injecté dans les scripts de déploiement
   Forge, qui y substituent leurs macros). Corps libre. Dernier paragraphe : les trailers, avec
   `Co-Authored-By` :
   ```
   Todo: T-042            (ou  n/a: <raison de 5 caractères ou plus>)
   Tests: tests/Feature/XTest.php   (ou  n/a: <raison>)
   Co-Authored-By: …
   ```
   `scripts/check-commit-dod.sh` (hook `commit-msg`) les contrôle : avertissement jusqu'à
   `DOD_ENFORCE_FROM`, refus ensuite. Le contrôle du sujet bloque dès maintenant.
3. Le hook `pre-commit` refuse un test qui n'étend pas `Tests\TestCase` et passe Pint sur les fichiers
   PHP indexés (avertissement jusqu'à `PINT_ENFORCE_FROM`, refus ensuite : faire T-002 avant).
4. Après le commit : la directive `<post-commit-review>` liste les agents à lancer (CLAUDE.md ›
   « Revue post-commit et registre de revue »).

**Jamais** `--no-verify`, `commit -n`, ni modification de `core.hooksPath` : un hook qui refuse se
corrige (le trailer, le statut d'un constat, ou la garde elle-même), il ne se contourne pas.

## Push

- **Toujours sur accord explicite de l'utilisateur**, à chaque fois.
- `git push origin main` depuis ce checkout. Le pre-push : registre de revue (chaque commit nouveau
  revu, aucun constat `CRITICAL`/`HIGH`/inconnu sans statut), contrat synchronisé, tests des hooks si
  l'outillage change, audit des dépendances si un lock change, puis la suite de tests (sur
  `inbox_testing`). Il peut prendre une à deux minutes : le lancer en arrière-plan si besoin.
- Un refus du pre-push n'est jamais contourné : `scripts/review-registry.sh status origin/main..HEAD`
  dit ce qui manque.

## Déploiement

Ce checkout EST le site de dev (`/home/forge/inbox-dev.myaeda.com/current` → `releases/84827353`) :
un fichier modifié est servi immédiatement, sans étape de déploiement. Il n'y a pas d'auto-déploiement
Forge, et l'utilisateur a décidé le 2026-12-04 de ne plus déployer par Forge : un déploiement Forge
créerait une nouvelle release et déplacerait `current` (le rappel de début de session le signale).

Après un changement de code servi :
- vues Blade : rien à faire (compilées à la volée) ;
- routes : rien à faire, elles ne sont PAS en cache (cache vidé le 2026-12-04 : il servait les
  anciennes routes au site comme aux tests). Ne pas lancer `route:cache` ; si
  `bootstrap/cache/routes-v7.php` réapparaît (un déploiement Forge), `php artisan route:clear` ;
- config : ne JAMAIS la mettre en cache (`config:cache`, `optimize` : refusés par la garde) ;
- assets : `npm run build` (écrit `public/build`) ; jamais `npm run dev` ici (il écrit `public/hot` et
  détache le site de ses assets compilés) ;
- jobs et commandes planifiées : `queue:restart` ne suffit pas, il n'arrête pas le démon (voir
  ci-dessous) ; les `queue:work` qu'il lance meurent seuls à chaque cycle, et lisent le nouveau code.
  Exception : `$timeout`, `$tries`, `$backoff`, `retryUntil` et la file d'un job sont figés dans la
  file au moment de l'envoi, et `uniqueId()`/`uniqueFor` dans le verrou d'unicité que prend le
  processus qui envoie (le worker le libère avec le nouveau code : une clé changée laisse le verrou
  courir `uniqueFor`) ; le démon envoie lui-même `ProcessEmailAddressJob` (à chaque relevé) et
  `SendSpamAlertJob` (tests qu'il passe en timeout ou termine, via `TestObserver`) : changer l'une de
  ces valeurs pour ces deux jobs demande de le redémarrer ;
- démon `emails:watch` (processus Forge 1274993, serveur 972169) : il garde l'ancien code en mémoire,
  et se relance seul toutes les heures (`--max-runtime=3600`) ; pour ne pas attendre, le redémarrer
  après un changement qu'il charge. Préférer un `kill -TERM` du seul processus du démon,
  `kill -TERM "$(pgrep -fx 'php8.5 artisan emails:watch')"` : il finit le relevé en cours, relève et
  drainage compris (jusqu'à 5 min), sort proprement, et Supervisor le relance aussitôt. Jamais
  `pkill -f emails:watch`, qui toucherait aussi le shell qui le lance et toute commande voisine
  contenant ce texte. Le motif des deux `pgrep` est la ligne `command=` de
  `/etc/supervisor/conf.d/daemon-1274993.conf` (à recopier après un changement de PHP). Si `kill`
  répond « `': not a pid or valid job spec », aucun démon ne correspond (relance en cours, ou motif
  périmé) ; « arguments must be process or job IDs », plusieurs : les lister par
  `pgrep -fax 'php8.5 artisan emails:watch'`. Un
  redémarrage Supervisor (API Forge `POST /servers/972169/background-processes/1274993/actions`, ou
  l'interface Forge, si c'est bien un `supervisorctl restart` : non vérifié) arrête tout le groupe
  (`stopasgroup`, `killasgroup`, `stopwaitsecs=60`) : un relevé de plus de 60 s y est coupé en plein
  job.

## Migrations

- Compatibles PostgreSQL ; `down()` défait réellement `up()`.
- `php artisan migrate --force` sur la base vivante `inbox` (APP_ENV=local) uniquement sur accord de
  l'utilisateur, après la revue du commit qui porte la migration.
- Une base vide se monte depuis `database/schema/pgsql-schema.sql` : une migration qui crée ou modifie
  une table de base doit garder ce dump cohérent (mais jamais `schema:dump` sur la base vivante sans
  accord : la garde le refuse).
