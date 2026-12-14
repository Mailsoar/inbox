# Tests

- **Base** : `inbox_testing` UNIQUEMENT. `phpunit.xml` force `DB_CONNECTION=pgsql` et
  `DB_DATABASE=inbox_testing` ; `tests/TestCase.php` lève une exception si la connexion résolue pointe
  ailleurs. Chaque test étend `Tests\TestCase` (le pre-commit refuse un test qui étend
  `Illuminate\Foundation\Testing\TestCase` ou `PHPUnit\Framework\TestCase` directement).
- **Config en cache = danger** : avec `bootstrap/cache/config.php`, Laravel ignore les valeurs de
  `phpunit.xml` et les tests tourneraient sur la base vivante `inbox` (`RefreshDatabase` la viderait).
  La garde Bash refuse tout lancement de tests tant que ce fichier existe :
  `php artisan config:clear`. Elle refuse aussi un lancement dans un répertoire qu'elle ne sait pas
  lire (`cd "$X"`, `cd $(…)`, `cd -`) : écrire le chemin en clair.
- `RefreshDatabase` est permis (sur `inbox_testing`, que Laravel reconstruit depuis
  `database/schema/pgsql-schema.sql` puis les migrations).
- Lancer : `php artisan test` (toute la suite), `php artisan test tests/Unit/XTest.php` (un fichier).
- **Tests d'abord** : un test qui reproduit le défaut, rouge sur l'ancien code, puis le correctif.
  Tant que T-095 est ouvert, un test qui lit `Artisan::output()` ne prouve rien s'il est le premier
  test `RefreshDatabase` de son processus (lancé seul par `--filter`, par exemple) : la sortie y est
  vide ; et jamais, T-095 fermé ou non, après un `$this->artisan()` dans le même test. Lire la
  sortie par `$this->artisan(...)->expectsOutputToContain()` / `doesntExpectOutputToContain()`, ou
  lancer dans le même `--filter` un test qui utilise `RefreshDatabase` et est DÉCLARÉ AVANT lui
  (PHPUnit suit l'ordre du fichier, pas celui du filtre). Ces attentes portent sur un MESSAGE (une
  écriture par `line()`, `info()`, `writeln()`…, plusieurs lignes s'il contient `\n`), et la
  première attente qui le reconnaît le prend seule (`PendingCommand` en fait des attentes Mockery
  sur `doWrite`, positives d'abord) ; une positive prend TOUS les messages qui contiennent son
  texte, pendant toute la commande. Donc, dans un même `$this->artisan()` : une
  `doesntExpectOutputToContain()` n'est vue que sur un message qu'aucune positive ne reconnaît, et
  deux `expectsOutputToContain()` qui ne trouvent leur texte que dans le même message font échouer
  la seconde. Des positives à texte distinctif, chacune sur son propre message ; une négative sur un
  message qu'aucune positive ne prend, ou dans son propre appel : un test à part sur le même état,
  ou, dans le même test, un PREMIER appel en `--dry-run` (si la commande en a un, pour un message
  identique dans les deux modes) — un second appel ordinaire relance la commande sur ce que le
  premier a laissé. Les doubles (mock, spy, `Http`) voient aussi ce que le `--dry-run` leur demande
  (celui de `gdpr:erase` interroge HubSpot) : aucune assertion de double qu'il peut satisfaire ou
  faire échouer (compte, ordre, `shouldHaveReceived`, `Http::assertSent`/`assertNotSent` sur une
  requête qu'il envoie aussi), ni réponse en file (`andReturn(a, b)`, `Http::sequence()`), dont il
  consomme une par appel du double ou par requête. Chaque appel chaîné jusqu'au bout, sans
  variable : un `PendingCommand` ne tourne qu'à sa destruction (ou à `->run()`/`->execute()`), mais
  ses attentes de sortie et de questions sont rangées dans le test dès qu'on les déclare ; chaque
  appel qui tourne prend toutes celles rangées jusque-là, celles des appels encore en attente
  comprises, puis les efface (le code de retour attendu, lui, reste sur son appel).
- La suite est verte depuis f2b7254 (T-001 fermé) : un échec est une régression. Le pre-push la
  refuse rouge à partir de `SUITE_ENFORCE_FROM`.
- **Tests de l'outillage** : `bash scripts/test-hooks.sh` (bac à sable sous /tmp, jamais ce checkout).
