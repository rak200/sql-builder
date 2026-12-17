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
use Rak200\SqlBuilder\Prepared\PreparedStatement;
```

## Contents

- [One dialect per connection](#one-dialect-per-connection)
- [Prepare, execute, fetch](#prepare-execute-fetch)
- [Bind each value with its type](#bind-each-value-with-its-type)
- [The id of a new row](#the-id-of-a-new-row)
- [Logging](#logging)

[↑ Back to top](#)

## One dialect per connection

Resolve the dialect from the DSN that PDO connects with, once, and prepare every statement for it:

```php
$dsn = 'sqlite::memory:';

$pdo = new PDO($dsn);
$dialect = Dialect::fromDsn($dsn); // SqliteDialect
```

`Dialect::fromDsn()` reads the driver's name in front of the first colon, so a PDO DSN resolves as
it is written:

```php
Dialect::fromDsn('mysql:host=db;dbname=app;charset=utf8mb4'); // MariaDbDialect
Dialect::fromDsn('pgsql:host=db;dbname=app');                 // PostgresDialect
```

A PDO DSN names no server version, so it resolves to the engine's base dialect. Where a version runs
more than the base renders, such as `RETURNING` on MariaDB 10.5, construct the versioned dialect, or
give the version in a URL DSN:

```php
Dialect::fromDsn('mariadb://db/app?version=10.5'); // MariaDb105Dialect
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

$pdo->prepare($insert->sql)->execute($insert->parameters); // true

$active = Select::create()
    ->select('id', 'name')
    ->from('users')
    ->where(Expr::eq('active', 1))
    ->prepare($dialect);

$statement = $pdo->prepare($active->sql);
$statement->execute($active->parameters);
$statement->fetchAll(PDO::FETCH_ASSOC); // [['id' => 1, 'name' => 'alice']]
```

What the dialect cannot render, `prepare()` refuses with `UnsupportedFeatureException`, before PDO
sees anything. What the engine rejects, PDO throws as a `PDOException`, its default since PHP 8.0.

To run one statement again with other values, give it keyed parameters and rebind them:
[Prepared statements](prepared-statements.md#wiring-into-pdo).

[↑ Back to top](#)

## Bind each value with its type

`execute($parameters)` sends every value as a string, and the engine converts it back where it can.
Where it cannot, the statement fails, or runs and matches nothing:

- **`false` arrives as `''`.** PostgreSQL rejects it for a `BOOLEAN`, MariaDB in its default strict
  mode rejects it for an `INT`, and SQLite stores the empty string.
- **SQLite converts a string back to a number only to compare it with a column of a numeric type.**
  Against anything else, such as `COUNT(*)`, it compares a number with a string, and orders every
  number before every string: `HAVING COUNT(*) > ?` matches no row, whatever the value.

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
```

Bind each value with the PDO type that its PHP type stands for, then execute with no arguments:

```php
function bindTyped(PDOStatement $statement, PreparedStatement $prepared): PDOStatement
{
    foreach ($prepared->parameters as $index => $value) {
        $statement->bindValue($index + 1, $value, match (true) {
            is_int($value) => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        });
    }

    return $statement;
}

$statement = bindTyped($pdo->prepare($crowded->sql), $crowded);
$statement->execute();
$statement->fetchAll(PDO::FETCH_ASSOC); // [['active' => 1, 'COUNT' => 2]]
```

`false` then arrives as a boolean, which PostgreSQL takes for a `BOOLEAN` and MariaDB and SQLite
store as `0`, under emulated and native prepares alike. PDO has no type for a float, so a float still
arrives as a string.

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

$statement = $pdo->prepare($insert->sql);
$statement->execute($insert->parameters);
$statement->fetchColumn(); // 4
```

It runs on PostgreSQL, on SQLite from 3.35, and on MariaDB from 10.5, through `MariaDb105Dialect`.
`MariaDbDialect` renders for the versions before it, and refuses it:

```php
Insert::create()->into('users')->columns('name')->values('erin')->returning('id')->toSql(new MariaDbDialect());
// UnsupportedFeatureException: ...
```

Without `RETURNING`, ask the connection right after the insert, with `lastInsertId()`. It returns a
string:

```php
$insert = Insert::create()->into('users')->columns('name', 'active')->values('erin', 0)->prepare($dialect);

$pdo->prepare($insert->sql)->execute($insert->parameters); // true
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

Log the SQL and its parameters apart, as PDO sent them:

```php
json_encode(['sql' => $active->sql, 'parameters' => $active->parameters]);
// {"sql":"SELECT `id`, `name` FROM `users` WHERE (`active` = ?)","parameters":[1]}
```

The parameters are request data, and often personal: log them only where such data may be kept. Do
not log `toSql()` instead. It writes the values into the SQL, which then reads like the statement
that ran, and is not the statement that ran: the engine received the SQL and the values apart.

[↑ Back to top](#)
