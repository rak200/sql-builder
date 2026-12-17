[← Docs index](README.md)

# INSERT

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
```

## Contents

- [Basic INSERT … VALUES](#basic-insert--values)
- [Multi-row](#multi-row)
- [INSERT … SELECT](#insert--select)
- [Portable upsert — `onConflict()`](#portable-upsert--onconflict)
- [Legacy MariaDB upsert — `onDuplicateKeyUpdate()`](#legacy-mariadb-upsert--onduplicatekeyupdate)
- [RETURNING](#returning)
- [Prepared statements](#prepared-statements)

[↑ Back to top](#)

## Basic INSERT … VALUES

```php
Insert::create()
    ->into('users')
    ->columns('id', 'name', 'email')
    ->values(1, 'alice', 'a@example.com');
// INSERT INTO `users` (`id`, `name`, `email`) VALUES (1, 'alice', 'a@example.com')
```

`columns()` declares the column list (and fixes the row arity for subsequent `values()` calls). `values()` takes its values in column order, and refuses named arguments, which PHP would hand over in the order written without matching any to its column. Scalar values are quoted automatically; `ExpressionInterface` arguments (raw SQL, function calls, sequences) pass through unchanged.

[↑ Back to top](#)

## Multi-row

Call `values()` multiple times:

```php
Insert::create()
    ->into('users')
    ->columns('name', 'email', 'created_at')
    ->values('Alice', 'alice@example.com', Expr::raw('NOW()'))
    ->values('Bob',   'bob@example.com',   Expr::raw('NOW()'));
// INSERT INTO `users` (`name`, `email`, `created_at`)
// VALUES ('Alice', 'alice@example.com', NOW()), ('Bob', 'bob@example.com', NOW())
```

Each row must have the same arity as the declared columns (or as the first row when `columns()` is omitted).

[↑ Back to top](#)

## INSERT … SELECT

```php
$source = Select::create()
    ->select('id', 'name')
    ->from('staging_users')
    ->where(Expr::raw('imported_at IS NULL'));

Insert::create()
    ->into('users')
    ->columns('id', 'name')
    ->select($source);
// INSERT INTO `users` (`id`, `name`) SELECT ...
```

`values()` and `select()` are mutually exclusive — mixing them throws.

[↑ Back to top](#)

## Portable upsert — `onConflict()`

The cross-dialect upsert clause: the same call site renders `ON CONFLICT … DO UPDATE` on PostgreSQL, SQLite and the default dialect, and is translated to `ON DUPLICATE KEY UPDATE` on MariaDB. The clause translates, but a reference to the incoming row does not. PostgreSQL and SQLite write it `EXCLUDED.email`, MariaDB writes it `VALUES(email)` and reads `EXCLUDED` as an unknown column, and a raw fragment renders as written, so it is chosen per dialect:

```php
$upsert = static fn (Dialect $dialect): string => Insert::create()
    ->into('users')
    ->columns('id', 'email')
    ->values(1, 'a@example.com')
    ->onConflict('id')
    ->doUpdate(['email' => Expr::raw($dialect instanceof MariaDbDialect ? 'VALUES(email)' : 'EXCLUDED.email')])
    ->toSql($dialect);

$upsert(new PostgresDialect());
// ... ON CONFLICT ("id") DO UPDATE SET "email" = EXCLUDED.email

$upsert(new MariaDbDialect());
// ... ON DUPLICATE KEY UPDATE `email` = VALUES(email) — translated
```

`onConflict()` accepts a string (single column) or array (composite). Pass `[]` to omit the target list. `DO NOTHING` then covers any conflict on every engine. `DO UPDATE` needs a target on PostgreSQL, whose dialects refuse it without one; SQLite accepts a targetless `DO UPDATE` from 3.35, and MariaDB ignores the target, since `ON DUPLICATE KEY UPDATE` names none.

On SQLite, an `INSERT … SELECT` with an upsert clause needs a `WHERE` in the SELECT, or SQLite reads the `ON` of `ON CONFLICT` as a join's. The SQLite dialect adds `WHERE TRUE` to a SELECT that has none:

```php
Insert::create()
    ->into('users')
    ->columns('id', 'email')
    ->select(Select::create()->select('id', 'email')->from('staging_users'))
    ->onConflict('id')
    ->doUpdate(['email' => Expr::raw('EXCLUDED.email')])
    ->toSql(new SqliteDialect());
// INSERT INTO `users` (`id`, `email`) SELECT `id`, `email` FROM `staging_users` WHERE TRUE
//   ON CONFLICT (`id`) DO UPDATE SET `email` = EXCLUDED.email
```

### `DO NOTHING`

```php
Insert::create()
    ->into('users')->columns('id', 'email')
    ->values(1, 'a@example.com')
    ->onConflict('id')
    ->doNothing();
// PostgreSQL: ... ON CONFLICT ("id") DO NOTHING
// MariaDB:    UnsupportedFeatureException: ... use INSERT IGNORE instead.
```

### `WHERE` filter on the conflict action

```php
Insert::create()
    ->into('users')->columns('id', 'last_login')
    ->values(1, Expr::raw('NOW()'))
    ->onConflict('id')
    ->doUpdate(['last_login' => Expr::raw('EXCLUDED.last_login')])
    ->onConflictWhere(Expr::raw('users.last_login < EXCLUDED.last_login'));
// PostgreSQL: ... ON CONFLICT ("id") DO UPDATE SET ... WHERE users.last_login < EXCLUDED.last_login
// SQLite:     ... ON CONFLICT (`id`) DO UPDATE SET ... WHERE users.last_login < EXCLUDED.last_login
// MariaDB:    UnsupportedFeatureException: ...
```

[↑ Back to top](#)

## Legacy MariaDB upsert — `onDuplicateKeyUpdate()`

For raw MariaDB-flavoured statements when you want to bypass the portable layer:

```php
Insert::create()
    ->into('users')
    ->columns('id', 'email')
    ->values(1, 'a@example.com')
    ->onDuplicateKeyUpdate('email', Expr::raw('VALUES(email)'));
// ... ON DUPLICATE KEY UPDATE `email` = VALUES(email)
// PostgreSQL, SQLite: UnsupportedFeatureException: ...
```

Mixing `onConflict()` and `onDuplicateKeyUpdate()` on the same statement throws — pick one.

[↑ Back to top](#)

## RETURNING

Supported on PostgreSQL, MariaDB ≥ 10.5, and SQLite ≥ 3.35, which rejects a qualified `t.*` there.

```php
Insert::create()
    ->into('users')
    ->columns('id', 'name')
    ->values(1, 'alice')
    ->returning('id', 'name');
// ... RETURNING `id`, `name`
// MariaDB: UnsupportedFeatureException: ...
```

On `MariaDbDialect` (base, < 10.5) it throws `UnsupportedFeatureException`. Use `MariaDb105Dialect` (or `Dialect::fromDsn('mariadb://h/db?version=10.5')`) to enable it on MariaDB.

[↑ Back to top](#)

## Prepared statements

```php
Insert::create()
    ->into('users')
    ->columns('id', 'name')
    ->values(Expr::param(0), Expr::param(1))
    ->prepare(new DefaultDialect());
// sql:        INSERT INTO `users` (`id`, `name`) VALUES (?, ?)
// parameters: [null, null] — the defaults, overridden per execution
```

Give the parameter a key when the same value goes in several positions. Each appearance is a `?` of its own, carrying the key's first value, and `bind()` rebinds all of them at once:

```php
$prepared = Insert::create()
    ->into('users')
    ->columns('id', 'created_by', 'updated_by')
    ->values(Expr::param('id', 1), Expr::param('user', 42), Expr::param('user'))
    ->prepare(new DefaultDialect());
// sql:        ... VALUES (?, ?, ?)
// parameters: [1, 42, 42]

$prepared->bind('user', 7);
// parameters: [1, 7, 7]
```

See [Prepared statements](prepared-statements.md).

[↑ Back to top](#)
