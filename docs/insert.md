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
use Rak200\SqlBuilder\Dml\Set;
```

## Contents

- [Basic INSERT … VALUES](#basic-insert--values)
- [Multi-row](#multi-row)
- [Rows from keyed records — `rows()`](#rows-from-keyed-records--rows)
- [Splitting a large insert — `chunk()`](#splitting-a-large-insert--chunk)
- [INSERT … SELECT](#insert--select)
- [A row of defaults — `defaultValues()`](#a-row-of-defaults--defaultvalues)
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

## Rows from keyed records — `rows()`

Data that arrives keyed, as a decoded request or a fetched row does, goes in with `rows()`. It takes the columns from the keys rather than from the order of the values:

```php
Insert::create()
    ->into('users')
    ->rows([
        ['name' => 'Alice', 'email' => 'alice@example.com'],
        ['email' => 'bob@example.com', 'name' => 'Bob'],
    ]);
// INSERT INTO `users` (`name`, `email`) VALUES ('Alice', 'alice@example.com'), ('Bob', 'bob@example.com')
```

The first record sets the column list when `columns()` has not, in the order of its keys. Every record must then hold exactly those columns, in any order, and its values go in the list's order.

A record with other columns is refused, and the call with it, so the statement is left as it was. `rows()` takes any iterable, a generator included, and reads each value as `values()` does.

The keys are names, which a request may not choose: a record built from one inserts whatever columns it names ([Security](security.md#names)).

[↑ Back to top](#)

## Splitting a large insert — `chunk()`

A prepared statement binds one placeholder for each value, and an engine takes only so many in one statement. `chunk()` splits the rows into statements of at most the rows it is given, each a copy with every other clause:

```php
$insert = Insert::create()
    ->into('events')
    ->rows([['id' => 1], ['id' => 2], ['id' => 3]])
    ->onConflict('id')
    ->doNothing();

$chunks = $insert->chunk(2);
$chunks[0];
// INSERT INTO `events` (`id`) VALUES (1), (2) ON CONFLICT (`id`) DO NOTHING
$chunks[1];
// INSERT INTO `events` (`id`) VALUES (3) ON CONFLICT (`id`) DO NOTHING
```

Run them in turn. Each chunk is a statement of its own, so run them in one transaction when the rows must land together. A statement with no row gives no chunk, and one that inserts the rows of a SELECT, or DEFAULT VALUES, is refused.

| Engine | Placeholders in one statement |
| --- | --- |
| PostgreSQL | 65,535 |
| MariaDB | 65,535 |
| SQLite | as many as it was built for: 32,766 upstream, 250,000 in the Debian and Alpine builds measured |

PostgreSQL and MariaDB count placeholders when PDO prepares on the server, which is PDO's default for PostgreSQL. PDO's emulated prepares, its default for MariaDB, send the values inline, and the size of the statement bounds them instead.

Each value that is not an expression binds one placeholder, so 1,000 rows of 20 columns bind 20,000.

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

`select()` takes a set operation as well, whose rows it inserts ([A set as a relation](set-operations.md#a-set-as-a-relation)). `values()` and `select()` are mutually exclusive — mixing them throws.

[↑ Back to top](#)

## A row of defaults — `defaultValues()`

Inserts one row in which every column takes its default, which is how a row goes into a table whose columns all have one:

```php
$ticket = Insert::create()->into('tickets')->defaultValues();
// PostgreSQL, SQLite: INSERT INTO ... DEFAULT VALUES
// MariaDB:            INSERT INTO `tickets` () VALUES ()
```

MariaDB has no `DEFAULT VALUES`, so its dialect writes the empty column list and row that MariaDB takes instead. The statement takes no `columns()`, `values()` or `select()`, and refuses each with `InvalidArgumentException`, before `defaultValues()` or after it. It takes `RETURNING`, and an upsert on PostgreSQL and MariaDB. SQLite has no upsert after `DEFAULT VALUES`, and its dialect throws `UnsupportedFeatureException`.

[↑ Back to top](#)

## Portable upsert — `onConflict()`

The cross-dialect upsert clause: the same call site renders `ON CONFLICT … DO UPDATE` on PostgreSQL, SQLite and the default dialect, and is translated to `ON DUPLICATE KEY UPDATE` on MariaDB. `Expr::excluded()` names a column of the row the statement tried to insert, which each engine spells its own way: `EXCLUDED.email` on PostgreSQL and SQLite, and `VALUES(email)` on MariaDB, which has no `EXCLUDED` row.

```php
$upsert = Insert::create()
    ->into('users')
    ->columns('id', 'email')
    ->values(1, 'a@example.com')
    ->onConflict('id')
    ->doUpdate(['email' => Expr::excluded('email')]);
// PostgreSQL: INSERT INTO "users" ("id", "email") VALUES (1, 'a@example.com')
//             ON CONFLICT ("id") DO UPDATE SET "email" = EXCLUDED."email"
// MariaDB:    INSERT INTO `users` (`id`, `email`) VALUES (1, 'a@example.com')
//             ON DUPLICATE KEY UPDATE `email` = VALUES(`email`)
```

`onConflict()` accepts a string (single column) or array (composite). Pass `[]` to omit the target list. `DO NOTHING` then covers any conflict on every engine. `DO UPDATE` needs a target on PostgreSQL, whose dialects refuse it without one; SQLite accepts a targetless `DO UPDATE` from 3.35. MariaDB ignores the target, since `ON DUPLICATE KEY UPDATE` names none, and resolves a conflict on any unique key, where PostgreSQL and SQLite raise a unique violation for a key the target does not name.

On SQLite, an `INSERT … SELECT` with an upsert clause needs a `WHERE` in the SELECT, or SQLite reads the `ON` of `ON CONFLICT` as a join's. The SQLite dialect adds `WHERE TRUE` to a SELECT that has none:

```php
Insert::create()
    ->into('users')
    ->columns('id', 'email')
    ->select(Select::create()->select('id', 'email')->from('staging_users'))
    ->onConflict('id')
    ->doUpdate(['email' => Expr::excluded('email')])
    ->toSql(new SqliteDialect());
// INSERT INTO `users` (`id`, `email`) SELECT `id`, `email` FROM `staging_users` WHERE TRUE
//   ON CONFLICT (`id`) DO UPDATE SET `email` = EXCLUDED.`email`
```

A set operation cannot take that `WHERE`, so the dialect reads it from a derived table that does:

```php
Insert::create()
    ->into('users')
    ->columns('id')
    ->select(Set::create(Select::create()->select('id')->from('staging_users'))->union(Select::create()->select('id')->from('invites')))
    ->onConflict('id')
    ->doNothing()
    ->toSql(new SqliteDialect());
// INSERT INTO `users` (`id`) SELECT * FROM (SELECT `id` FROM `staging_users` UNION SELECT `id` FROM `invites`) WHERE TRUE
//   ON CONFLICT (`id`) DO NOTHING
```

### `DO NOTHING`

```php
$ignore = Insert::create()
    ->into('users')->columns('id', 'email')
    ->values(1, 'a@example.com')
    ->onConflict('id')
    ->doNothing();
// PostgreSQL: INSERT INTO "users" ("id", "email") VALUES (1, 'a@example.com') ON CONFLICT ("id") DO NOTHING
// MariaDB:    INSERT INTO `users` (`id`, `email`) VALUES (1, 'a@example.com')
//             ON DUPLICATE KEY UPDATE `users`.`id` = `users`.`id`
```

MariaDB has no `DO NOTHING`. Its dialect writes an `ON DUPLICATE KEY UPDATE` that sets one column to itself, which leaves the existing row as it was and counts it as no row changed. The column is the first conflict column, else the first inserted one; with neither, the dialect throws `UnsupportedFeatureException`. It is qualified with the table, because after an `INSERT … SELECT` from a table with a column of the same name, MariaDB rejects the bare name as ambiguous.

`INSERT IGNORE` skips a duplicate as well, but it also turns other errors into warnings: a value too long for its column is stored cut short, and a row whose foreign key has no parent is skipped. The translation leaves both as errors.

Two differences remain between the engines, measured on MariaDB 10.5, 11.8 and 13.1:

- A conflict on a unique key the target does not name is skipped on MariaDB, and raises a unique violation on PostgreSQL and SQLite.
- With `RETURNING`, MariaDB returns the existing row for a conflict, and PostgreSQL and SQLite return none.

### A constraint as the target — `onConflictConstraint()`

PostgreSQL also takes a constraint's name as the target, in place of its columns:

```php
Insert::create()
    ->into('users')->columns('id', 'email')
    ->values(1, 'a@example.com')
    ->onConflictConstraint('uq_users_email')
    ->doUpdate(['email' => Expr::excluded('email')])
    ->toSql(new PostgresDialect());
// INSERT INTO "users" ("id", "email") VALUES (1, 'a@example.com')
//   ON CONFLICT ON CONSTRAINT "uq_users_email" DO UPDATE SET "email" = EXCLUDED."email"
```

The name is quoted whole, as one identifier. It must name a constraint: PostgreSQL rejects the name of a unique index created on its own, which `onConflict()` reaches through its columns. MariaDB and SQLite have no such target, and their dialects throw `UnsupportedFeatureException`.

### `WHERE` filter on the conflict action

```php
$touch = Insert::create()
    ->into('users')->columns('id', 'last_login')
    ->values(1, Expr::raw('NOW()'))
    ->onConflict('id')
    ->doUpdate(['last_login' => Expr::excluded('last_login')])
    ->onConflictWhere(Expr::lt('users.last_login', Expr::excluded('last_login')));
// PostgreSQL: ... DO UPDATE SET "last_login" = EXCLUDED."last_login" WHERE ("users"."last_login" < EXCLUDED."last_login")
// SQLite:     ... DO UPDATE SET `last_login` = EXCLUDED.`last_login` WHERE (`users`.`last_login` < EXCLUDED.`last_login`)
// MariaDB:    UnsupportedFeatureException: MariaDB / MySQL do not support a WHERE clause on conflict resolution.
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

`Expr::excluded('email')` renders the same ``VALUES(`email`)`` there, quoted, on MariaDB. Mixing `onConflict()` and `onDuplicateKeyUpdate()` on the same statement throws — pick one.

[↑ Back to top](#)

## RETURNING

Supported on PostgreSQL, on MariaDB from 10.5, and on SQLite from 3.35, which rejects a qualified
`t.*` there.

```php
Insert::create()
    ->into('users')
    ->columns('id', 'name')
    ->values(1, 'alice')
    ->returning('id', 'name');
// ... RETURNING `id`, `name`
// MariaDB: UnsupportedFeatureException: ...
```

A MariaDB dialect renders it for 10.5 or a later version, which `Dialect::fromPdo()` takes from the
server, and throws `UnsupportedFeatureException` for an earlier one or for none:

```php
Insert::create()->into('users')->columns('id')->values(1)->returning('id')->toSql(new MariaDbDialect('10.5'));
// INSERT INTO `users` (`id`) VALUES (1) RETURNING `id`
```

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
