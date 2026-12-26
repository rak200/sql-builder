# sql-builder

[![CI](https://github.com/rak200/sql-builder/actions/workflows/ci.yml/badge.svg)](https://github.com/rak200/sql-builder/actions/workflows/ci.yml)
[![Coverage](https://codecov.io/gh/rak200/sql-builder/graph/badge.svg)](https://codecov.io/gh/rak200/sql-builder)
[![Mutation testing](https://img.shields.io/badge/Infection-min%20covered%20MSI%20100%25-brightgreen?logo=php&logoColor=white)](infection.json5.dist)
[![Latest tag](https://img.shields.io/github/v/tag/rak200/sql-builder?sort=semver)](https://github.com/rak200/sql-builder/tags)
[![PHP](https://img.shields.io/badge/php-8.4%2B-777bb4?logo=php&logoColor=white)](https://www.php.net/)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen?logo=php&logoColor=white)](https://phpstan.org/)
[![Code style](https://img.shields.io/badge/code%20style-PHP--CS--Fixer-blue?logo=php&logoColor=white)](.php-cs-fixer.dist.php)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)
[![SemVer](https://img.shields.io/badge/semver-2.0.0-blue)](https://semver.org/spec/v2.0.0.html)
[![Keep a Changelog](https://img.shields.io/badge/changelog-Keep%20a%20Changelog-orange)](CHANGELOG.md)

Fluent SQL query and schema builder for PHP 8.4+. No ORM — generates SQL strings via a type-safe, chainable API.

## Contents

- [Installation](#installation)
- [Overview](#overview)
- [DML — Queries](#dml--queries)
- [DDL — Schema](#ddl--schema)
- [Expressions](#expressions)
- [Status & Roadmap](#status--roadmap)
- [Versioning](#versioning)
- [License](#license)

[↑ Back to top](#)

## Installation

```bash
composer require rak200/sql-builder
```

It renders for MariaDB 12.3 and later, PostgreSQL 18 and later, and SQLite 3.39 and later. A dialect
refuses an older MariaDB or PostgreSQL ([Versions](docs/dialects.md#versions)), for which the 0.19
releases are the last.

[↑ Back to top](#)

## Overview

| Layer | Classes | Purpose |
|-------|---------|---------|
| **DML** | `Select`, `Set`, `Insert`, `Update`, `Delete`, `Merge` | Query building (SELECT, set operations, DML, SQL:2003 MERGE) |
| **DDL** | `Table`, `Column`, `View`, `Sequence`, `EnumType`, `Index`, `Grant`, `Revoke`, constraints | Schema definition |
| **Common** | `Expr` (factory), `Expression\*`, `Reference\*`, `Join`, `Order`, `Window`, `Statement` (the type of a whole statement) | Shared building blocks |
| **Enums** | `Operator\Binary`, `Operator\Math`, `Sort\Direction`, … | Type-safe SQL keywords |

📖 **Full documentation**: [`docs/`](docs/README.md) — getting started, expressions, JSON documents, every builder, dialects, and prepared statements with runnable examples.

[↑ Back to top](#)

## DML — Queries

### SELECT

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Dml\Select;

$query = Select::create()
    ->select('id', 'name', 'email')
    ->from('users', 'u')
    ->where(Expr::binary('u.active', Binary::Eq, 1))
    ->orderBy('u.name', Direction::ASC)
    ->limit(20)
    ->offset(0);

echo $query; // SELECT `id`, `name`, `email` FROM `users` AS `u` WHERE ...
```

### JOIN

`Select` exposes a dedicated method per join type — `join()` (INNER), `leftJoin()`, `rightJoin()`, `fullJoin()`, `crossJoin()`, plus `naturalJoin()` / `naturalLeftJoin()` / … and `joinUsing()` / `leftJoinUsing()` / … variants for `USING (...)` joins.

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Dml\Select;

$query = Select::create()
    ->select('u.name', 'r.role')
    ->from('users', 'u')
    ->join(
        'roles',
        'r',
        Expr::binary('u.role_id', Binary::Eq, Expr::ref('r.id'))
    );
```

### Common Table Expressions (`WITH`)

```php
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

$totals = Select::create()
    ->select('user_id', Expr::count('*'))
    ->from('orders')
    ->groupBy('user_id');

$query = Select::create()
    ->with('order_totals', $totals)
    ->select('user_id')
    ->from('order_totals');

// Recursive
$base = Select::create()->select(Expr::val(1));
$step = Select::create()
    ->select(Expr::raw('n + 1'))
    ->from('numbers')
    ->where(Expr::binary('n', Binary::Lt, 10));

$recursive = Select::create()
    ->withRecursive('numbers', Set::create($base)->union($step, all: true), ['n'])
    ->select('n')
    ->from('numbers');
```

### Window functions (`OVER`)

```php
use Rak200\SqlBuilder\Common\Window;

$running = Expr::over(
    Expr::sum('amount'),
    Window::create()
        ->partitionBy('user_id')
        ->orderBy('paid_at')
        ->rows('BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW')
)->as('running_total');

$query = Select::create()->select('user_id', $running)->from('payments');
```

`Window` exposes `partitionBy()`, `orderBy()`, plus `rows()` / `range()` / `groups()` shorthands or a raw `frame()` setter for any standards-compliant frame clause. MariaDB has no `GROUPS` frame, and its dialects refuse `groups()`.

### `CASE WHEN`

```php
// Searched CASE
Expr::case()
    ->when(Expr::binary('amount', Binary::Gt, 100), Expr::val('high'))
    ->when(Expr::binary('amount', Binary::Gt, 10),  Expr::val('medium'))
    ->else(Expr::val('low'))
    ->as('bucket');

// Simple CASE
Expr::case('status')
    ->when('active', 1)
    ->when('inactive', 0)
    ->else(-1);
```

In simple form, scalar `when()` values are auto-wrapped as literals. In searched form, the condition must be an `ExpressionInterface` (typically a binary expression).

### `GROUP BY` extensions — `ROLLUP`, `CUBE`, `GROUPING SETS`

```php
use Rak200\SqlBuilder\Common\Expr;

Select::create()
    ->select('region', 'product', Expr::sum('amount'))
    ->from('sales')
    ->groupBy(Expr::rollup('region', 'product'));

Select::create()
    ->select('region', 'product', Expr::sum('amount'))
    ->from('sales')
    ->groupBy(Expr::groupingSets(['region', 'product'], ['region'], []));
```

Pass arrays to `groupingSets()` to declare tuples; `[]` emits the SQL grand-total grouping `()`. MariaDB has only `WITH ROLLUP`: its dialect renders a `GROUP BY` that is one `ROLLUP` that way and refuses `CUBE` and `GROUPING SETS`.

### `LATERAL` joins

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;

$recent = Select::create()
    ->select('order_id')
    ->from('orders')
    ->where(Expr::binary('orders.user_id', Binary::Eq, Expr::ref('u.id')))
    ->limit(5);

Select::create()
    ->select('u.id', 'recent.order_id')
    ->from('users', 'u')
    ->lateralJoin($recent, 'recent', Expr::raw('TRUE'));
// SELECT ... FROM `users` AS `u` INNER JOIN LATERAL (SELECT ...) AS `recent` ON TRUE
```

`Select` also exposes `leftLateralJoin()` and `crossLateralJoin()`. The subquery on the right of a `LATERAL` join may reference columns from earlier `FROM` items. MariaDB has no lateral join, and its dialect refuses one.

### Set operations (UNION, EXCEPT, INTERSECT)

```php
use Rak200\SqlBuilder\Dml\Set;

$customers = Select::create()->select('name')->from('customers');
$suppliers = Select::create()->select('name')->from('suppliers');
$partners  = Select::create()->select('name')->from('partners');
$banned    = Select::create()->select('name')->from('banned');
$verified  = Select::create()->select('name')->from('verified');

$union = Set::create($customers)
    ->union($suppliers)              // UNION
    ->union($partners, all: true)    // UNION ALL
    ->except($banned)                // EXCEPT
    ->intersect($verified)           // INTERSECT
    ->orderBy('name')
    ->limit(50);
```

### INSERT

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dml\Insert;

// Multi-row literal values
$insert = Insert::create()
    ->into('users')
    ->columns('name', 'email', 'created_at')
    ->values('Alice', 'alice@example.com', Expr::raw('NOW()'))
    ->values('Bob',   'bob@example.com',   Expr::raw('NOW()'));

// INSERT ... SELECT
$selectQuery = Select::create()->select('id', 'name')->from('users');

$archive = Insert::create()
    ->into('users_archive')
    ->columns('id', 'name')
    ->select($selectQuery);

// MariaDB upsert with RETURNING: PostgreSQL has no ON DUPLICATE KEY UPDATE
$upsert = Insert::create()
    ->into('users')
    ->columns('id', 'email')
    ->values(1, 'a@example.com')
    ->onDuplicateKeyUpdate('email', Expr::raw('VALUES(email)'))
    ->returning('id');
```

Scalar values are quoted automatically; `ExpressionInterface` arguments (e.g. `Expr::raw('NOW()')`, sequences) pass through unchanged.

#### Portable upsert — `onConflict()`

`onConflict()` is the cross-dialect upsert clause. On the default, Postgres and SQLite dialects it renders the SQL-standard `ON CONFLICT (cols) DO UPDATE SET ...`; on MariaDB / MySQL it is automatically translated to `ON DUPLICATE KEY UPDATE`. `Expr::excluded()` names a column of the incoming row, which PostgreSQL and SQLite write `EXCLUDED.col` and MariaDB `VALUES(col)`, so one definition renders on every dialect.

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dml\Insert;

$upsert = Insert::create()
    ->into('users')
    ->columns('id', 'email')
    ->values(1, 'a@example.com')
    ->onConflict('id')
    ->doUpdate(['email' => Expr::excluded('email')]);
// PostgreSQL: ... ON CONFLICT ("id") DO UPDATE SET "email" = EXCLUDED."email"
// MariaDB:    ... ON DUPLICATE KEY UPDATE `email` = VALUES(`email`)

$ignore = Insert::create()
    ->into('users')->columns('id')->values(1)
    ->onConflict('id')->doNothing();
// PostgreSQL: ... ON CONFLICT ("id") DO NOTHING
// MariaDB:    ... ON DUPLICATE KEY UPDATE `users`.`id` = `users`.`id`
```

`onConflictWhere(predicate)` adds a `WHERE` filter to the `DO UPDATE` action and `onConflictConstraint()` names a constraint as the target, both on Postgres only, and `defaultValues()` inserts a row of defaults. [INSERT](docs/insert.md#portable-upsert--onconflict) has what each engine does differently. For raw MariaDB-flavoured statements the legacy `onDuplicateKeyUpdate()` is still available; mixing the two on the same statement throws.

### UPDATE

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Dml\Update;

$update = Update::create()
    ->table('users', 'u')
    ->set('name', 'New Name')
    ->set('updated_at', Expr::raw('NOW()'))
    ->where(Expr::binary('id', Binary::Eq, 1));

// Reading another table: UPDATE ... FROM, or MariaDB's multi-table UPDATE
$renamed = Update::create()
    ->table('users', 'u')
    ->set('name', Expr::ref('a.new_name'))
    ->from('audit', 'a')
    ->where(Expr::binary('u.id', Binary::Eq, Expr::ref('a.user_id')));

// ORDER BY / LIMIT, which MariaDB takes
$batch = Update::create()
    ->table('users')
    ->set('processed', 1)
    ->where(Expr::binary('processed', Binary::Eq, 0))
    ->orderBy('id', Direction::DESC)
    ->limit(100);
```

WHERE conditions can be incrementally composed with `andWhere()` and `orWhere()`, and
`whereEquals()` matches each column of a map with its value, every value bound, on SELECT, UPDATE and
DELETE alike.

### DELETE

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Dml\Delete;

$delete = Delete::create()
    ->from('users')
    ->where(Expr::binary('active', Binary::Eq, 0));

// Reading another table: DELETE ... USING, MariaDB's multi-table DELETE, or SQLite's WHERE EXISTS
$banned = Delete::create()
    ->from('users', 'u')
    ->using('audit', 'a')
    ->where(Expr::binary('u.id', Binary::Eq, Expr::ref('a.user_id')));

// ORDER BY / LIMIT, which MariaDB takes
$batch = Delete::create()
    ->from('users')
    ->where(Expr::binary('active', Binary::Eq, 0))
    ->orderBy('id', Direction::DESC)
    ->limit(100);
```

### MERGE (SQL:2003)

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Dml\Merge;

$merge = Merge::create()
    ->into('target', 't')
    ->using('source', 's')
    ->on(Expr::binary('t.id', Binary::Eq, Expr::ref('s.id')))
    ->whenMatchedUpdate(['name' => Expr::ref('s.name')])
    ->whenNotMatchedInsert(['id', 'name'], [Expr::ref('s.id'), Expr::ref('s.name')]);
```

Branch helpers: `whenMatchedUpdate(assignments, predicate?)`, `whenMatchedDelete(predicate?)`, `whenNotMatchedInsert(columns, values, predicate?)`, `whenDoNothing(matched, predicate?)`. Branches are emitted in declaration order. `MERGE` is accepted on the default dialect and on `PostgresDialect`; MariaDB / MySQL and SQLite throw `UnsupportedFeatureException` (use `Insert::onConflict()` or `Insert::onDuplicateKeyUpdate()` there).

[↑ Back to top](#)

## DDL — Schema

### Table

`Table::create()` builds a `CREATE TABLE` statement; use `column()` / `constraint()` (or their plural `columns()` / `constraints()` variants) to populate it. The `addColumn()` / `dropColumn()` / `dropConstraint()` family is reserved for `Table::alter()` mode.

```php
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Table;

$table = Table::create('users')
    ->column(Column::create('id', DataType::BigInt)->autoIncrement()->nullable(false))
    ->column(Column::create('email', DataType::VarChar)->length(255)->nullable(false))
    ->constraint(PrimaryKey::create()->columns(['id']));

echo $table; // CREATE TABLE `users` (`id` BIGINT NOT NULL AUTO_INCREMENT, ...)
```

`ALTER TABLE`:

```php
$alter = Table::alter('users')
    ->addColumn(Column::create('created_at', DataType::DateTime))
    ->dropColumn('legacy_flag')
    ->renameColumn('email', 'email_address');
```

### Unique constraint

```php
use Rak200\SqlBuilder\Ddl\UniqueKey;

UniqueKey::create('uq_users_email')->columns(['email']);
// CONSTRAINT `uq_users_email` UNIQUE (`email`)

UniqueKey::create('uq_users_email')->columns(['email'])->nullsNotDistinct();
// CONSTRAINT `uq_users_email` UNIQUE NULLS NOT DISTINCT (`email`) — PostgreSQL
```

`NULLS [NOT] DISTINCT` is accepted on the default dialect and on PostgreSQL. MariaDB / MySQL and SQLite throw `UnsupportedFeatureException`, since none of them has an equivalent.

### Foreign key

`ForeignKey::create()` requires a constraint name; `columns()` and `references()` both take arrays.

```php
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;

$fk = ForeignKey::create('fk_users_role_id')
    ->columns(['role_id'])
    ->references('roles', ['id'])
    ->onDelete(ForeignKeyAction::CASCADE);
```

### View

The view body is supplied via `query()`. `orReplace()` and `ifNotExists()` are mutually exclusive.

```php
use Rak200\SqlBuilder\Ddl\View;

$view = View::create('active_users')
    ->orReplace()
    ->query($selectQuery);
```

### Sequence

```php
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;

$seq = Sequence::create('order_id_seq')
    ->startWith(1000)
    ->incrementBy(1)
    ->noMaxValue()
    ->cache(20);

$orders = Table::create('orders')
    ->column(Column::create('id', DataType::BigInt)->nullable(false)->sequence($seq));
```

### Drop / truncate

Every DDL builder exposes a `drop()` factory; `Table` additionally exposes `truncate()`. `IF EXISTS`, `CASCADE` / `RESTRICT` and `RESTART IDENTITY` / `CONTINUE IDENTITY` are fluent modifiers.

```php
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;

echo Table::drop('users')->ifExists()->cascade();
// DROP TABLE IF EXISTS `users` CASCADE

echo Table::truncate('users')->restartIdentity()->cascade();
// TRUNCATE TABLE `users` RESTART IDENTITY CASCADE

echo View::drop('active_users')->ifExists();
// DROP VIEW IF EXISTS `active_users`

echo Index::drop('idx_users_email')->ifExists()->cascade();
// DROP INDEX IF EXISTS `idx_users_email` CASCADE

// MariaDB requires the parent table
Index::drop('idx_users_email')->table('users');
// MariaDB: DROP INDEX `idx_users_email` ON `users`

echo Sequence::drop('order_id_seq')->ifExists()->cascade();
// DROP SEQUENCE IF EXISTS `order_id_seq` CASCADE
```

MariaDB rejects PostgreSQL-only TRUNCATE modifiers (`RESTART IDENTITY`, `CONTINUE IDENTITY`, `CASCADE`, `RESTRICT`) with `UnsupportedFeatureException`. SQLite has no TRUNCATE, and its dialect renders `DELETE FROM` instead. `DROP INDEX` on MariaDB requires the parent table — see {@see MariaDbDialect}.

### Undoing a statement (`reverse()`)

Each DDL builder gives the statement that undoes it with `reverse()`, and refuses one it holds no definition of, such as a `DROP TABLE`, with an `IrreversibleException`. A migration written as a list of statements is undone by each one's reverse, the last first — see [Migrations](docs/migrations.md). `Schema::diff()` gives the `ALTER TABLE` between two definitions of a table, which reverses to the diff back — see [Schema diff](docs/schema-diff.md).

```php
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Reversible;
use Rak200\SqlBuilder\Ddl\Table;

$up = [
    Table::alter('orders')->addColumn(Column::create('total', DataType::Int)),
    Index::create('ix_orders_total')->table('orders')->columns(['total']),
];

$down = array_map(static fn (Reversible $statement): Reversible => $statement->reverse(), array_reverse($up));

echo $down[0];
// DROP INDEX `ix_orders_total`

echo $down[1];
// ALTER TABLE `orders` DROP COLUMN `total`
```

[↑ Back to top](#)

## Expressions

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;

$adult  = Expr::binary('age', Binary::Ge, 18);                // (`age` >= 18)
$admin  = Expr::eq('role', 'admin');                         // sql: (`role` = ?) — the second operand always binds
$listed = Expr::in('id', [1, 2, 3]);                         // sql: (`id` IN (?, ?, ?))
Expr::between('age', 18, 65);                                // sql: (`age` BETWEEN ? AND ?)
Expr::isNull('deleted_at');                                  // (`deleted_at` IS NULL)
Expr::and($adult, $admin, $listed);                          // ((... AND ...) AND ...)
Expr::or($adult, $admin);                                    // ((`age` >= 18) OR (`role` = 'admin'))
Expr::not($admin);                                           // NOT ((`role` = 'admin'))
Expr::exists(Select::create()->from('orders'));              // EXISTS (SELECT * FROM `orders`)
Expr::count('*');                                            // COUNT(*) AS `COUNT`
Expr::func('COALESCE', Expr::ref('nickname'), Expr::val('guest')); // COALESCE(`nickname`, 'guest')
Expr::raw('NOW()');                                          // NOW()
```

Use `Expr::col()` for SELECT projections (supports an alias), `Expr::ref()` for column references inside conditions/`ORDER BY`/`GROUP BY`, and `Expr::identifier()` for bare names in `USING (...)`. A dot separates the parts of a name; one that is part of it is written `\.`, as in `'auth.user\.rule'`, and `Name::escape()` escapes a name held in a variable — see [Names](docs/names.md).

[↑ Back to top](#)

## Status & Roadmap

Early development, **unstable**. The API may still break between `0.x` releases, and the library is not yet recommended for production use. The current version is the *Latest tag* badge above, and [CHANGELOG.md](CHANGELOG.md) records what each release changed.

### What works today

- **DML:** `Select` (DISTINCT and `distinctOn()`, JOINs incl. NATURAL/USING/LATERAL, WHERE/AND/OR, GROUP BY with `ROLLUP` / `CUBE` / `GROUPING SETS`, HAVING/OR HAVING, ORDER BY with NULL placement, LIMIT/OFFSET, subqueries, a `reset*()` for each clause, pagination with `page()`, `toCount()`, `toExists()` and keyset `seekAfter()`, row locks with `forUpdate()`, `forShare()`, `noWait()` and `skipLocked()`), `Set` (UNION, EXCEPT and INTERSECT, each with or without ALL) with ORDER BY/LIMIT/OFFSET on the combined result and the same pagination, taken wherever a `Select` is, `Insert` (single/multi-row VALUES, rows from keyed records with `rows()` and `chunk()` to split a large insert, INSERT ... SELECT, a row of defaults, portable `onConflict()->doUpdate()` / `->doNothing()` with `Expr::excluded()` for the incoming row, legacy `onDuplicateKeyUpdate()`, RETURNING), `Update` (SET, `setAll()` from a map, other tables read with `from()`, as MariaDB's multi-table UPDATE there, WHERE, ORDER BY/LIMIT, RETURNING), `Delete` (other tables read with `using()`, as MariaDB's multi-table DELETE there and SQLite's `WHERE EXISTS`, WHERE, ORDER BY/LIMIT, RETURNING), `Merge` (SQL:2003 — `WHEN MATCHED THEN UPDATE/DELETE/DO NOTHING`, `WHEN NOT MATCHED THEN INSERT/DO NOTHING`, optional branch predicates, RETURNING). Every builder takes `when()`, `unless()` and `tap()`, to add a step only where a condition holds.
- **DDL:** `Table` (CREATE, ALTER, DROP, TRUNCATE — with IF NOT EXISTS / IF EXISTS / CASCADE / RESTRICT / RESTART IDENTITY / CONTINUE IDENTITY modifiers and ADD/DROP/MODIFY/RENAME column, ADD/DROP CONSTRAINT, with NOT VALID and VALIDATE CONSTRAINT on PostgreSQL, ADD/DROP INDEX, RENAME TO in ALTER mode, under the LOCK and ALGORITHM given on MariaDB, `comment()` and `charset()` on the table, and `toStatements()` for the statements an engine takes it in: an index after its table on PostgreSQL and SQLite, and a comment as a `COMMENT ON` of its own on PostgreSQL), `Column` (with `precision()` for a decimal's scale, `generatedAs()` for a column computed from its row, `values()` for an `ENUM` or a `SET`, `enumType()` for an enumerated type of PostgreSQL, `unsigned()`, `charset()`, `collation()`, `onUpdateCurrentTimestamp()` and `comment()`), `View` (CREATE with OR REPLACE / TEMPORARY / IF NOT EXISTS / WITH CHECK OPTION, plus DROP), `Sequence` (CREATE, ALTER incl. RESTART / NEXTVAL, and DROP), `EnumType` (CREATE, ALTER and DROP TYPE of PostgreSQL's enumerated types), `Index` (CREATE with IF NOT EXISTS, keys that are expressions or sorted by an `Order`, a partial `WHERE`, `USING`, `INCLUDE` and `CONCURRENTLY`, and DROP), `Schema` (CREATE / DROP / ALTER ... RENAME TO; on MariaDB simulated as table-name prefixing), `Grant` and `Revoke` (privileges on a table, its columns, a sequence, a schema and what it holds or comes to hold, with `withGrantOption()` and `cascade()`), and constraints (`PrimaryKey`, `UniqueKey` with optional `NULLS [NOT] DISTINCT`, `ForeignKey`, `Check`). Every DDL builder gives `reverse()`, the statement that undoes it, and `Schema::diff()` gives the `ALTER TABLE` between two definitions of a table.
- **Expressions:** value predicates (`Expr::eq()`, `in()`, `between()`, `isNull()` and their kin), whose second operand is always a value, and `Expr::equals()`, a map of column to value; search helpers (`Expr::contains()`, `startsWith()`, `endsWith()`) that match text as it was typed, `ilike()`, and `regexp()`, each able to ignore case on every engine that can; binary/unary operators (compact mnemonics `Eq`/`Ne`/`Gt`/`Lt`/`Ge`/`Le`, plus null-safe `NullSafeEq`/`NullSafeNe` that emit `IS [NOT] DISTINCT FROM` on the default/Postgres dialect, `<=>` / `NOT (<=>)` on MariaDB and `IS` / `IS NOT` on SQLite), AND/OR groups, EXISTS, subqueries, function calls, aggregates (`COUNT`, `SUM`, `AVG`, `MIN`, `MAX`, and `Expr::stringAgg()`), each taking `filter()`, functions every dialect writes in its engine's form (`Expr::concat()`, `cast()`, `random()`, `extract()`, `dateAdd()`), JSON documents read at a path, as text, tested for a key, searched for a scalar and counted (`Expr::json()`, `jsonContains()`, `jsonLength()`), `CASE WHEN` (searched and simple forms), window functions (`OVER (PARTITION BY ... ORDER BY ... ROWS/RANGE/GROUPS ...)`), `GROUP BY` grouping extensions (`ROLLUP`, `CUBE`, `GROUPING SETS`), raw SQL escape hatches (`Expr::raw()`, and `Expr::sql()`, whose placeholders take values), identifier and value quoting.
- **SELECT extensions:** Common Table Expressions (`WITH name [(cols)] AS (...)`) with `Select::with()` / `withRecursive()`, including multi-CTE and recursive bodies via `Set` unions.
- **Parameter binding:** opt-in `prepare(Dialect): PreparedStatement` on every DML builder. `Expr::param(int|string, mixed)` declares a value under a key, and existing `Expression\Value` instances auto-convert in bind mode. Every placeholder is `?` on every dialect, a key used twice is two placeholders carrying its first value, and `PreparedStatement::bind($key, $value)` rebinds all of them, so a statement runs again with new values on any engine and in either prepare mode. `toDebugSql()` writes the current values into the SQL to read it, at the placeholders the binder recorded, and `json_encode()` writes the SQL and its values apart, for a log.
- **Statement types:** every builder of a whole statement is a `Statement`, which renders for a dialect with `toSql()` and `toStatements()`, and a DML one is a `PreparableStatement`, so code that receives a builder it did not build renders it without asking which it is. [Statements](docs/statements.md) has both, and a loop that runs any of them.
- **Static analysis:** every input written as SQL (`Expr::raw()`, `Expr::sql()`'s template, `Expr::func()`'s name, the `Window` frame methods and `Check::condition()`) takes a `literal-string`, and a PHPStan rule in `extension.neon` reports a string on the value side of `Expr::binary()` that may hold request data; `Expr::pick()` chooses a column from a list of the ones a request may name. [Static analysis](docs/static-analysis.md) has both.
- **UUID columns:** `DataType::Uuid` for DDL plus `Expr::uuid(value)` / `Expr::uuidColumn(name)` for DML. PostgreSQL gets the native `UUID` type with `::uuid` casts on literals/parameters where the type can't be inferred; MariaDB stores as `BINARY(16)` with transparent `UNHEX(...)` / `HEX(...)` conversion at value and projection boundaries — same pattern as the schema simulation — or in its own `UUID` type with `UuidStorage::Native`; SQLite keeps the text, in a `TEXT` column.
- **Dialects:** abstract `Dialect` base with a permissive `DefaultDialect`, vendor dialects (`MariaDbDialect`, `PostgresDialect`, `SqliteDialect`) that render for the version of their engine they are given, from MariaDB 12.3 and PostgreSQL 18, one renderer class per component, runtime selection via `Dialect::fromPdo()` from a connection or `Dialect::fromDsn()`, opt-in per-call rendering via `toSql(Dialect)`. Vendor-specific feature gates (e.g. PostgreSQL rejects `ON DUPLICATE KEY UPDATE`, MariaDB before 13.0 rejects `RETURNING` on UPDATE) raise `UnsupportedFeatureException`, and `supports(Feature)` answers before anything renders.
- **Tests:** PHPUnit 13, with every test class naming what it covers. `composer test` runs the suite, and `composer coverage` and `composer mutation` hold its two floors. The integration suite executes statements on SQLite in memory through `SqliteDialect`, and its `database` group runs in CI against MariaDB and PostgreSQL, and skips on a machine without them.

[↑ Back to top](#)

## Versioning

Follows [Semantic Versioning](https://semver.org). A version is never typed: `release-please` derives it from the Conventional Commit titles merged since the last tag and opens a Release PR, and merging that pull request tags the release and writes [CHANGELOG.md](CHANGELOG.md).

[↑ Back to top](#)

## License

MIT

[↑ Back to top](#)
