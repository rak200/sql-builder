[← Docs index](README.md)

# PDO cookbook

The library renders SQL and runs none of it: PDO runs what it renders. These recipes join the two
with nothing but PDO. They use SQLite in memory, so that each runs as it is written; on MariaDB and
PostgreSQL only the DSN changes, and where an engine behaves differently, the recipe says so.

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
```

## Contents

- [One dialect per connection](#one-dialect-per-connection)
- [Prepare, execute, fetch](#prepare-execute-fetch)
- [Why each value binds with its type](#why-each-value-binds-with-its-type)
- [The id of a new row](#the-id-of-a-new-row)
- [Logging](#logging)

[↑ Back to top](#)

## One dialect per connection

Resolve the dialect from the connection, once, and prepare every statement for it:

```php
$pdo = new PDO('sqlite::memory:');
$dialect = Dialect::fromPdo($pdo); // SqliteDialect
```

`Dialect::fromPdo()` asks the server which engine and which version it is, so the dialect renders
what that version runs and refuses what it does not, `RETURNING` on MariaDB from 10.5 among them,
with no version to keep in step with the server by hand.

`Dialect::fromDsn()` resolves a dialect without a connection, from the driver's name in front of the
first colon, and a PDO DSN carries no version, so it gives the engine's dialect with none, which
refuses everything a version of the engine brought:

```php
Dialect::fromDsn('mysql:host=db;dbname=app;charset=utf8mb4'); // MariaDbDialect
Dialect::fromDsn('pgsql:host=db;dbname=app');                 // PostgresDialect
```

Where there is no connection to ask, give the version to the dialect, or in a URL DSN:

```php
new MariaDbDialect('11.8');                        // MariaDbDialect
Dialect::fromDsn('mariadb://db/app?version=11.8'); // MariaDb105Dialect
```

A query rendered with no dialect, `(string) $query`, goes through the default dialect, which is no
engine's own. It is for reading, not for running.

[↑ Back to top](#)

## Prepare, execute, fetch

```php
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, active INTEGER NOT NULL)');

$insert = Insert::create()
    ->into('users')
    ->columns('name', 'active')
    ->values('alice', 1)
    ->prepare($dialect);

$insert->bindTo($pdo->prepare($insert->sql))->execute(); // true

$active = Select::create()
    ->select('id', 'name')
    ->from('users')
    ->where(Expr::eq('active', 1))
    ->prepare($dialect);

$statement = $active->bindTo($pdo->prepare($active->sql));
$statement->execute();
$statement->fetchAll(PDO::FETCH_ASSOC); // [['id' => 1, 'name' => 'alice']]
```

`bindTo()` binds each value with its type, and returns the statement it was given, which then
executes with no arguments.

What the dialect cannot render, `prepare()` refuses with `UnsupportedFeatureException`, and a value
no placeholder can carry, such as an array, with `InvalidArgumentException`, before PDO sees
anything. What the engine rejects, PDO throws as a `PDOException`, its default since PHP 8.0.

To run one statement again with other values, give it keyed parameters and rebind them:
[Prepared statements](prepared-statements.md#wiring-into-pdo).

[↑ Back to top](#)

## Why each value binds with its type

`execute($prepared->parameters)` would send every value as a string, and the engine converts it back
where it can. Where it cannot, the statement fails, or runs and matches nothing:

- **`false` arrives as `''`.** PostgreSQL rejects it for a `BOOLEAN`, MariaDB in its default strict
  mode rejects it for an `INT`, and SQLite stores the empty string.
- **SQLite converts a string back to a number only to compare it with a column of a numeric type.**
  Against anything else, such as `COUNT(*)`, it compares a number with a string, and orders every
  number before every string: `HAVING COUNT(*) > ?` matches no row, whatever the value.
- **A float is rounded to 14 digits**, or as many as PHP's `precision` setting says, so the statement
  stores another value, or looks for one: `0.1 + 0.2` arrives as `0.3`.

```php
$pdo->exec("INSERT INTO users (name, active) VALUES ('bob', 1), ('carol', 0)");

$crowded = Select::create()
    ->select('active', Expr::count())
    ->from('users')
    ->groupBy('active')
    ->having(Expr::gt(Expr::count(), 1))
    ->prepare($dialect);

$statement = $pdo->prepare($crowded->sql);
$statement->execute($crowded->parameters);
$statement->fetchAll(PDO::FETCH_ASSOC); // [] — COUNT(*) was compared with the string '1'

$statement = $crowded->bindTo($pdo->prepare($crowded->sql));
$statement->execute();
$statement->fetchAll(PDO::FETCH_ASSOC); // [['active' => 1, 'COUNT' => 2]]
```

Bound with its type, `false` arrives as a boolean, which PostgreSQL takes for a `BOOLEAN` and MariaDB
and SQLite store as `0`, under emulated and native prepares alike. PDO has no type for a float, so
`bindTo()` sends it as a string too, but writes the string itself, with every digit the float needs to
read back as itself:

```php
$pdo->exec('CREATE TABLE readings (value REAL)');
$reading = Insert::create()->into('readings')->columns('value')->values(0.1 + 0.2)->prepare($dialect);

$pdo->prepare($reading->sql)->execute($reading->parameters);
$reading->bindTo($pdo->prepare($reading->sql))->execute();

$pdo->query('SELECT value FROM readings')->fetchAll(PDO::FETCH_COLUMN); // [0.3, 0.30000000000000004]
```

**Round a float you computed before an integer column takes it.** `19.99 * 100` is
`1998.9999999999998`, which PostgreSQL refuses for an `INTEGER`, as it refuses `3.7`. MariaDB rounds
it, and SQLite stores it as it is.

A backed enum binds as its value, and a date and time as the text the dialect writes for it, with
its UTC offset on PostgreSQL: [what a placeholder carries](prepared-statements.md#what-a-placeholder-carries).

[↑ Back to top](#)

## The id of a new row

`RETURNING` hands back what the statement wrote, as a result set:

```php
$insert = Insert::create()
    ->into('users')
    ->columns('name', 'active')
    ->values('dave', 1)
    ->returning('id')
    ->prepare($dialect);

$statement = $insert->bindTo($pdo->prepare($insert->sql));
$statement->execute();
$statement->fetchColumn(); // 4
```

It runs on PostgreSQL, on SQLite from 3.35, and on MariaDB from 10.5, through a dialect for 10.5
or later, which is what `Dialect::fromPdo()` gives a connection to one. A MariaDB dialect for an
earlier version, or for none, refuses it:

```php
Insert::create()->into('users')->columns('name')->values('erin')->returning('id')->toSql(new MariaDbDialect());
// UnsupportedFeatureException: ...
```

Without `RETURNING`, ask the connection right after the insert, with `lastInsertId()`. It returns a
string:

```php
$insert = Insert::create()->into('users')->columns('name', 'active')->values('erin', 0)->prepare($dialect);

$insert->bindTo($pdo->prepare($insert->sql))->execute(); // true
$pdo->lastInsertId(); // 5 — as a string
```

What it returns differs by engine:

- **MariaDB**: the `AUTO_INCREMENT` value of the connection's last insert. After an insert of several
  rows, it is the first row's.
- **PostgreSQL**: called with no name, `lastval()`, the value the session last took from *any*
  sequence, which is another sequence's when one advanced after the insert. Name the sequence,
  `$pdo->lastInsertId('users_id_seq')`, or use `RETURNING`.
- **SQLite**: the `rowid` of the connection's last inserted row. After an insert of several rows, it
  is the last row's.

[↑ Back to top](#)

## Logging

Log the SQL and its parameters apart, as PDO sent them, which is what the statement encodes to:

```php
json_encode($active);
// {"sql":"SELECT `id`, `name` FROM `users` WHERE (`active` = ?)","parameters":[1]}
```

The parameters are request data, and often personal: log them only where such data may be kept. Do
not log `toDebugSql()` or `toSql()` instead. Both write the values into the SQL, which then reads
like the statement that ran, and is not the statement that ran: the engine received the SQL and the
values apart. `toDebugSql()` is for reading one statement, or pasting it into a console, as
[Prepared statements](prepared-statements.md#reading-a-statement--todebugsql) shows.

[↑ Back to top](#)
