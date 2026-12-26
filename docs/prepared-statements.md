[← Docs index](README.md)

# Prepared statements

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
```

When user input flows into value positions, **always** use prepared statements rather than inlining values. The library produces SQL with placeholders and a parallel parameter array; you hand both to PDO (or any driver that accepts the same shape).

**Only a value becomes a placeholder, and a plain string operand is not one: it is a column reference.** `Expr::binary('email', Binary::Eq, $input)` compares two columns whatever `$input` holds, and request data arrives as strings. Bind it with `Expr::val($input)` or `Expr::param('email', $input)`, or use a [value predicate](expressions.md#value-predicates), `Expr::eq('email', $input)`, whose second operand is always a value. A string that lands in an identifier is quoted as one name, so it fails as an unknown column rather than becoming SQL, but it is never bound.

## Contents

- [API](#api)
- [What a placeholder carries](#what-a-placeholder-carries)
- [Inline values become anonymous placeholders](#inline-values-become-anonymous-placeholders)
- [Explicit parameters with `Expr::param()`](#explicit-parameters-with-exprparam)
- [Placeholder shapes by dialect](#placeholder-shapes-by-dialect)
- [Reuse semantics](#reuse-semantics)
- [Anonymous mode in detail](#anonymous-mode-in-detail)
- [Wiring into PDO](#wiring-into-pdo)
- [Reading a statement — `toDebugSql()`](#reading-a-statement--todebugsql)
- [Edge cases](#edge-cases)
- [Dialect singleton safety](#dialect-singleton-safety)

[↑ Back to top](#)

## API

Every DML builder and every expression has a `prepare(Dialect $dialect)` method that returns a `PreparedStatement`. `PreparableStatement` is the type of such a builder, for [code that did not build it](statements.md). A `PreparedStatement` carries:

- `public readonly string $sql`: the statement, where every placeholder is `?`.
- `public private(set) array $parameters`: one value per `?`, in order.
- `public readonly array $positions`: each key, with the positions of its placeholders.
- `public function bind(int|string $key, mixed $value): static`: sets a key's value in every position it holds.
- `public function types(): array`: the PDO type of each value, in order.
- `public function bindTo(PDOStatement $statement): PDOStatement`: binds each value to a PDO statement with its type, and returns the statement.
- `public function toDebugSql(): string`: the SQL with each current value written in place of its placeholder, to read. [Reading a statement](#reading-a-statement--todebugsql) shows it.
- `public function jsonSerialize(): array`: the SQL and its values apart, which `json_encode()` writes as `{"sql": …, "parameters": […]}`, the record for a log.

`prepare()` builds it through the binder's `prepared()`, with `__construct(string $sql, array $parameters = [], array $positions = [], ?Dialect $dialect = null, array $offsets = [], array $escapes = [])`: the three properties above, the dialect it prepared for, and where each placeholder's `?` and each literal `??` sit in the SQL, in bytes.

Run it with `bindTo()` and `execute()` with no arguments. `execute($parameters)` sends every value as a string, and some values do not survive that: `false` arrives as `''`, which PostgreSQL rejects for a `BOOLEAN`, and MariaDB in its default strict mode for an `INT`, and a float is rounded to 14 digits. [Wiring into PDO](#wiring-into-pdo) has each.

`$parameters` is read-only from outside: a key can stand in several placeholders, and `bind()` changes all of them at once, where assigning one entry would leave the others behind.

[↑ Back to top](#)

## What a placeholder carries

Every value in `$parameters` is one PDO binds: null, a bool, an int, a float or a string. The dialect the statement is prepared for converts any other value, under `prepare()` and in `bind()`, as it does inline:

- a backed enum becomes its value;
- a date and time becomes the text the dialect writes for it, `Dialect::dateTimeLiteral()`, even when its class has a string of its own;
- a `Stringable` becomes its string.

```php
$at = new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('-03:00'));

Insert::create()->into('events')->columns('at')->values($at)->prepare(new DefaultDialect())->parameters;
// ['2026-12-16 10:00:00']
Insert::create()->into('events')->columns('at')->values($at)->prepare(new PostgresDialect())->parameters;
// ['2026-12-16 10:00:00-03:00']
```

A date and time is written in its own time zone, with its microseconds when it has any. PostgreSQL also receives its offset, which a `TIMESTAMPTZ` column needs to store the instant the value names, and which a `TIMESTAMP` column ignores. MariaDB rejects an offset, and reads the time in the session's time zone; SQLite keeps the text. A `DATE` column keeps the date, and a column without fractional seconds drops them: MariaDB truncates them, PostgreSQL rounds.

Any other value is refused with `InvalidArgumentException` while the statement is prepared, rather than when PDO fails to bind it: an array, a pure enum, an object of any other kind.

```php
new PreparedStatement('SELECT ?', [new ArrayObject()]); // InvalidArgumentException: Cannot bind a value of type ArrayObject.
```

`types()` gives each value's PDO type: `PDO::PARAM_INT` for an int, `PDO::PARAM_BOOL` for a bool, `PDO::PARAM_NULL` for null, and `PDO::PARAM_STR` for a string and for a float, which PDO has no type of its own for. A float stays one in `$parameters`, and PDO rounds it as it writes the string, so bind it with `bindTo()`, which [writes every digit](#wiring-into-pdo).

```php
new PreparedStatement('SELECT ?, ?, ?, ?', [7, false, null, 'x'])->types();
// [1, 5, 0, 2] — PDO::PARAM_INT, PDO::PARAM_BOOL, PDO::PARAM_NULL, PDO::PARAM_STR
```

[↑ Back to top](#)

## Inline values become anonymous placeholders

In bind mode, every `Expr::val()` value is automatically converted to a placeholder. You don't have to rewrite existing builders:

```php
$prepared = Select::create()
    ->from('users')
    ->where(Expr::binary('id', Binary::Eq, 1))
    ->prepare(new DefaultDialect());

$prepared->sql;        // SELECT * FROM `users` WHERE (`id` = ?)
$prepared->parameters; // [1]
```

The same builder rendered with `(string) $query` would inline `1` directly; under `prepare()` it becomes `?` plus the value in `$parameters`.

[↑ Back to top](#)

## Explicit parameters with `Expr::param()`

To rebind a value between runs, or to use one value in several places, declare it with a key:

```php
Expr::param(0);                  // parameters: [null] — key 0, no default
Expr::param(0, 1);               // parameters: [1] — key 0, default 1
Expr::param('user_id');          // parameters: [null] — key 'user_id', no default
Expr::param('user_id', 1);       // parameters: [1] — key 'user_id', default 1
```

An integer key and a string key behave the same: either is a label for `bind()`, never a position in the SQL.

[↑ Back to top](#)

## Placeholder shapes by dialect

| Dialect | Anonymous values | `Expr::param(int $i)` | `Expr::param(string $name)` |
|---------|------------------|----------------------|----------------------------|
| every dialect | `?` | `?` per appearance, each with the key's first value | `?` per appearance, each with the key's first value |

The shapes come from the binder that a dialect's `newBinder()` hands to `prepare()`, which is `Rak200\SqlBuilder\Prepared\Binder` on every dialect here. `?` is the one placeholder every supported engine binds in either prepare mode, and PDO rewrites it into each driver's own form: on PostgreSQL, `pdo_pgsql` turns it into `$1`, `$2`, … and prepares the statement on the server. A `$1` written into the SQL directly is not a PDO placeholder, so PDO passes it through and binds nothing to it.

**The binder also records where each placeholder sits in the SQL**, which `toDebugSql()` reads. No piece of the SQL knows where it will sit in the whole, so `prepare()` turns the binder's `marking()` on before it renders: each placeholder `bind()` returns, and each literal question mark `questionMark()` returns for PDO, is then a mark carrying a random part, which no text the statement holds can pass for. The binder's `prepared()` finds each mark in the finished SQL, writes the `?` or `??` it stands for, records where it sits, and makes the statement. A mark out of the order its value was bound in, repeated or missing is refused with `LogicException`, since those values would bind to the wrong placeholders.

A dialect for another engine can override `newBinder()` to return its own binder, a `Binder` subclass, which still has to record each key's positions, since `bind()` reads them. If its `bind()` returns `?` itself rather than what `Binder::bind()` returns, its statements run, and `toDebugSql()` refuses them, as they do not know where their placeholders sit.

[↑ Back to top](#)

## Reuse semantics

**A key used twice is two placeholders that `bind()` keeps together.** Each appearance renders its own `?` and takes its own entry, and every entry carries the value the key was first bound with. `positions` records where they are:

```php
$prepared = Select::create()
    ->from('orders')
    ->where(Expr::binary('user_id', Binary::Eq, Expr::param('uid', 7)))
    ->andWhere(Expr::binary('owner_id', Binary::Eq, Expr::param('uid')))
    ->andWhere(Expr::binary('status', Binary::Eq, Expr::val('paid')))
    ->prepare(new PostgresDialect());

$prepared->sql;        // ... WHERE ((("user_id" = ?) AND ("owner_id" = ?)) AND ("status" = ?))
$prepared->parameters; // [7, 7, 'paid']
$prepared->positions;  // ['uid' => [0, 1]]

$prepared->bind('uid', 42);
$prepared->parameters; // [42, 42, 'paid']
```

A later appearance takes the key's first value whatever value it was given, so `Expr::param(0, 1)` followed by `Expr::param(0)` binds `[1, 1]`. The reuse happens here rather than in the SQL: a named placeholder used twice fails on MariaDB under native prepares, and named and positional placeholders in one statement fail on MariaDB and PostgreSQL and bind the wrong values on SQLite. With every placeholder a `?`, a key and an inline value share a statement freely, and nothing depends on the driver's prepare mode.

[↑ Back to top](#)

## Anonymous mode in detail

When you don't use `Expr::param()`, inline values still become placeholders — but they get no key, so they always get a fresh slot:

```php
$prepared = Select::create()
    ->from('users')
    ->where(Expr::binary('id', Binary::Eq, 1))
    ->andWhere(Expr::binary('id', Binary::Eq, 1))    // same literal!
    ->prepare(new PostgresDialect());

$prepared->sql;        // ... WHERE (("id" = ?) AND ("id" = ?))
$prepared->parameters; // [1, 1]
```

To bind one value in several places, or to rebind it, declare it with a key (`Expr::param('id', 1)`).

[↑ Back to top](#)

## Wiring into PDO

```php
$prepared = Select::create()
    ->from('users')
    ->where(Expr::binary('id', Binary::Eq, Expr::param('id')))
    ->prepare(new DefaultDialect());

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');

$stmt = $pdo->prepare($prepared->sql);

$prepared->bind('id', 42)->bindTo($stmt)->execute();

// The same statement, run again
$prepared->bind('id', 43)->bindTo($stmt)->execute();
```

`bind()` refuses a key that no placeholder carries, with `InvalidArgumentException`, so a typo fails where it is made rather than as a NULL at execution. On MariaDB it refuses a [text that is not a UUID](dialects.md#text-that-is-not-a-uuid) for a key in `Expr::uuid()` the same way. The statement keeps the value it had.

`bindTo()` binds each value with `PDOStatement::bindValue()` and its type from `types()`, under native and emulated prepares alike. `execute($prepared->parameters)` sends every value as a string instead, and the engine converts it back where it can:

- **`false` arrives as `''`.** PostgreSQL rejects it for a `BOOLEAN`, MariaDB in its default strict mode rejects it for an `INT`, and SQLite stores the empty string.
- **On SQLite, a number arrives as text.** SQLite converts it back only to compare it with a column of a numeric type. Against anything else, such as `COUNT(*)`, `LENGTH(name)`, `COALESCE(a, 0)` or `a + 0`, it compares a number with a string, which it orders before every string: `HAVING COUNT(*) > ?` matches no row whatever the value, without an error.
- **A float is rounded** to 14 digits, or as many as PHP's `precision` setting says. The statement then stores another value, or looks for one: `0.1 + 0.2` arrives as `0.3`.

A float has no PDO type of its own, so `bindTo()` sends it as a string too, but one it writes itself, with every digit the float needs to read back as itself, as [an inline float](expressions.md#literals-and-raw-sql) has. A whole one of up to 17 digits has no decimal point, so an integer column takes it.

[↑ Back to top](#)

## Reading a statement — `toDebugSql()`

**`toDebugSql()` writes each current value into the SQL in place of its placeholder**, as the
dialect the statement was prepared for writes a value inline, and each `??` that PDO reads as a
literal question mark as the one `?` the engine receives. It reads what `toSql()` cannot: a builder
holding `Expr::param()` throws there, and `__toString()` renders through the default dialect, not
the one the statement runs on.

```php
$debug = Select::create()
    ->from('posts')
    ->where(Expr::eq('title', "It's ? here"))
    ->andWhere(Expr::binary('author_id', Binary::Eq, Expr::param('author', 7)))
    ->prepare(new PostgresDialect());

$debug->sql;
// SELECT * FROM "posts" WHERE (("title" = ?) AND ("author_id" = ?))
$debug->toDebugSql();
// SELECT * FROM "posts" WHERE (("title" = 'It''s ? here') AND ("author_id" = 7))
$debug->bind('author', 9)->toDebugSql();
// SELECT * FROM "posts" WHERE (("title" = 'It''s ? here') AND ("author_id" = 9))
```

**Each value goes where the binder recorded its placeholder, never where a `?` is found.** A
question mark inside a quoted value, an identifier or a comment is not a placeholder, nor is PDO's
`??`, and a search for `?` would write a value into each of them, as it would into the title above.
[Placeholder shapes by dialect](#placeholder-shapes-by-dialect) describes how `prepare()` records
where each one sits. A statement made with `new PreparedStatement()` knows only what it is told:
`toDebugSql()` refuses one that has values and is not told where their placeholders sit, or is told
an offset that misses its `?` or `??`, with `LogicException`.

**It is not the statement that runs.** The engine receives the SQL and the values apart, and
converts each value from its PDO type, never from this text, which holds every value, request data
included. It is for reading, or for pasting into a console, where the
[limits of inline quoting](security.md#values-rendered-inline) apply as they do to `toSql()`.

For a log, encode the statement instead. `PreparedStatement` implements `JsonSerializable`, and
`json_encode()` writes the SQL and its values apart, as PDO is sent them:

```php
json_encode($debug);
// {"sql":"SELECT * FROM \"posts\" WHERE ((\"title\" = ?) AND (\"author_id\" = ?))","parameters":["It's ? here",9]}
```

[↑ Back to top](#)

## Edge cases

- **Outside `prepare()`**: rendering a builder containing `Expr::param()` via `__toString()` or `toSql()` (no binder attached) throws `LogicException`. The placeholder cannot be rendered without a binder. To read such a statement with its values, prepare it and call [`toDebugSql()`](#reading-a-statement--todebugsql).
- **Arrays**: no placeholder carries a list, so an array is refused as one value, under `prepare()` as inline, and `PreparedStatement::bind()` refuses one too, as it refuses any [value PDO cannot bind](#what-a-placeholder-carries). On the right of `IN` and `NOT IN` an array is a list instead, one placeholder per item: `Expr::in('id', [1, 2])` renders `` (`id` IN (?, ?)) ``, and an empty list renders `(1 = 0)`, or `(1 = 1)` for `NOT IN`.
- **`IS NULL`, `IS TRUE`, `IS FALSE`** keep their keywords under `prepare()`: `Expr::binary('a', Binary::Is, null)` and `Expr::isNull('a')` render `` (`a` IS NULL) ``, never `IS ?`, which MariaDB and PostgreSQL reject.
- **`Expr::raw()`** never becomes a placeholder — it's the explicit "I know what I'm doing, pass this through" escape hatch. Don't put user input there.
- **`LIMIT` / `OFFSET`**: these are inlined integers even in bind mode (most drivers can't bind LIMIT placeholders portably). Pass `Expr::param()` to `limit()` is not supported — the builder requires `int`.

[↑ Back to top](#)

## Dialect singleton safety

`prepare(Dialect)` clones the dialect before attaching a binder, so the process-wide `Dialect::default()` singleton is never mutated. The clone resets its renderer cache so its renderers point at the clone — there's no leakage even when nested expressions reach back through their renderers.

[↑ Back to top](#)
