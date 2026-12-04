# Tests

- **Base** : `inbox_testing` UNIQUEMENT. `phpunit.xml` force `DB_CONNECTION=pgsql` et
  `DB_DATABASE=inbox_testing` ; `tests/TestCase.php` lève une exception si la connexion résolue pointe
  ailleurs. Chaque test étend `Tests\TestCase` (le pre-commit refuse un test qui étend
  `Illuminate\Foundation\Testing\TestCase` ou `PHPUnit\Framework\TestCase` directement).
- **Config en cache = danger** : avec `bootstrap/cache/config.php`, Laravel ignore les valeurs de
  `phpunit.xml` et les tests tourneraient sur la base vivante `inbox` (`RefreshDatabase` la viderait).
  La garde Bash refuse tout lancement de tests tant que ce fichier existe :
  `php artisan config:clear`.
- `RefreshDatabase` est permis (sur `inbox_testing`, que Laravel reconstruit depuis
  `database/schema/pgsql-schema.sql` puis les migrations).
- Lancer : `php artisan test` (toute la suite), `php artisan test tests/Unit/XTest.php` (un fichier).
- **Tests d'abord** : un test qui reproduit le défaut, rouge sur l'ancien code, puis le correctif.
- La suite est rouge : les anciens échecs sont ceux de T-001 (les compter avec `php artisan test`).
  Le pre-push la refusera rouge à partir de `SUITE_ENFORCE_FROM`.
- **Tests de l'outillage** : `bash scripts/test-hooks.sh` (bac à sable sous /tmp, jamais ce checkout).
