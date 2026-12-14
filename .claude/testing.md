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
  vide ; et jamais, T-095 fermé ou non, après un `$this->artisan()` dans le même test. Lire la sortie
  par `$this->artisan(...)->expectsOutputToContain()` / `doesntExpectOutputToContain()`, ou lancer
  dans le même `--filter` un test qui utilise `RefreshDatabase` et est DÉCLARÉ AVANT lui (PHPUnit
  suit l'ordre du fichier, pas celui du filtre). Ces attentes portent sur une LIGNE affichée, et la
  première qui la reconnaît la prend seule (Mockery) : dans un même `$this->artisan()`, un
  `doesntExpectOutputToContain()` ne voit pas un texte affiché sur la ligne d'un
  `expectsOutputToContain()`, et deux `expectsOutputToContain()` sur la même ligne font échouer le
  second. Une attente positive par ligne ; une négative dans son propre appel, ou sur une ligne
  qu'aucune positive ne prend.
- La suite est verte depuis f2b7254 (T-001 fermé) : un échec est une régression. Le pre-push la
  refuse rouge à partir de `SUITE_ENFORCE_FROM`.
- **Tests de l'outillage** : `bash scripts/test-hooks.sh` (bac à sable sous /tmp, jamais ce checkout).
