# MySQL integration tests

Tests under `tests/Mysql` run against a real MySQL database (foreign keys,
row locks, MySQL-only migrations). The fast SQLite suite (`tests/Unit`,
`tests/Feature`) is unchanged.

## One-time setup

Create an empty database whose name ends in `_testing` on the same server
and user as `.env`:

```sql
CREATE DATABASE stocky_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Nothing else: `RefreshDatabase` loads `database/schema/mysql-schema.sql`
and runs any newer migrations on the first test.

## Run

```bash
php artisan test --configuration=phpunit.mysql.xml
```

Tests refuse to run unless the connection is MySQL and the database name
ends in `_testing` (or `_testing_<suffix>`), so the development database can
never be touched. Parallel runs each use their own database:
`DB_DATABASE=stocky_testing_p1 php artisan test --configuration=phpunit.mysql.xml`.

## Writing tests

Extend `Tests\Mysql\MysqlTestCase`. Helpers: `retailBasics()` (currency,
warehouses, unit, category, customer, cash/card methods, settings),
`stockedVariant()`, `owner()` / `userWith([...permissions])`, `signIn()`,
`stockOf()`.

## Refreshing the schema snapshot

After adding migrations you can regenerate the snapshot (optional; newer
migrations also run on top of it):

```bash
DB_DATABASE=stocky_testing php artisan migrate --force
DB_DATABASE=stocky_testing php artisan schema:dump --database=mysql
```
