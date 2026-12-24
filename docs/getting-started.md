[← Docs index](README.md)

# Getting started

## Contents

- [Installation](#installation)
- [Your first query](#your-first-query)
- [Mental model](#mental-model)
- [Inline values vs prepared statements](#inline-values-vs-prepared-statements)
- [What's next](#whats-next)

[↑ Back to top](#)

## Installation

```bash
composer require rak200/sql-builder
```

Requires **PHP 8.4+**. The library has two runtime dependencies (`rak200/collections`, `rak200/utils`) that composer resolves automatically.

[↑ Back to top](#)

## Your first query

```php
<?php

require 'vendor/autoload.php';

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Dml\Select;

$query = Select::create()
    ->select('id', 'name')
    ->from('users')
    ->where(Expr::binary('id', Binary::Eq, 1));

echo $query;
// SELECT `id`, `name` FROM `users` WHERE (`id` = 1)
```

That's it — `echo $query` calls `__toString()`, which renders the SQL through the default dialect, with its values written in: a rendering to read. To run a query, prepare it for your connection's dialect and pass the result to PDO, as the [PDO cookbook](pdo-cookbook.md) shows.

[↑ Back to top](#)

## Mental model

The library has three layers:

1. **Builders** (`Select`, `Insert`, `Update`, `Delete`, `Merge`, `Set`, `Table`, …) — fluent state containers. Calling `->where(...)` does nothing more than append to an internal array. They do not render anything until you ask. Each is a `Statement`, the type to take where your code [receives a builder it did not build](statements.md).
2. **Expressions** (`Expr::col(...)`, `Expr::binary(...)`, `Expr::raw(...)`, …) — the smaller pieces that go into builders. All implement `ExpressionInterface` so you can compose freely.
3. **Dialects** (`DefaultDialect`, `PostgresDialect`, `MariaDbDialect`, `SqliteDialect`, …) — own the actual SQL rendering. The default dialect is permissive; vendor dialects override individual renderers to reject, simulate, or translate features.

Rendering always goes through a dialect:

```php
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

$query->__toString();                       // SELECT `id`, `name` FROM `users` WHERE (`id` = 1)
$query->toSql(new PostgresDialect());       // SELECT "id", "name" FROM "users" WHERE ("id" = 1)
$query->toSql(Dialect::fromDsn('pgsql://localhost/app')); // SELECT "id", "name" FROM ... — the dialect a DSN names
```

With a connection open, `Dialect::fromPdo($pdo)` gives the dialect for its server, at the server's
version, so that it renders what that version runs and refuses the rest.

There is **no execution layer**. The library produces SQL strings and (via `prepare()`) parameter arrays — you wire those into PDO, your ORM, your migration runner, anything that takes raw SQL.

[↑ Back to top](#)

## Inline values vs prepared statements

Two modes for binding values into SQL.

**Inline** (default — direct call to `__toString()` / `toSql()`):

```php
$sql = (string) Select::create()
    ->from('users')
    ->where(Expr::binary('id', Binary::Eq, 1));
// SELECT * FROM `users` WHERE (`id` = 1)
```

The dialect's `quoteValue()` escapes scalars and inlines them.

**Prepared** (via `prepare(Dialect)`):

```php
use Rak200\SqlBuilder\Dialect\DefaultDialect;

$prepared = Select::create()
    ->from('users')
    ->where(Expr::binary('id', Binary::Eq, Expr::param(0)))
    ->prepare(new DefaultDialect());

$prepared->sql;        // SELECT * FROM `users` WHERE (`id` = ?)
$prepared->parameters; // [null]

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');

$statement = $prepared->bind(0, 1)->bindTo($pdo->prepare($prepared->sql));
$statement->execute(); // true
```

Run prepared statements, and keep the inline rendering for reading: it quotes values for the string syntax each engine reads by default, and a server set otherwise can read them differently ([Security](security.md#values-rendered-inline)). The library emits `?` for every value on every dialect, the one placeholder every supported engine binds in either prepare mode, and `PreparedStatement::bind()` rebinds a keyed value wherever it appears — see [Prepared statements](prepared-statements.md) for details.

[↑ Back to top](#)

## What's next

- [Expressions](expressions.md) — the building blocks behind every clause
- [DML — SELECT](select.md) — the most-used builder, with all the join / where / group / order options
- [Dialects](dialects.md) — switching dialects, vendor-specific gates, writing your own

[↑ Back to top](#)
