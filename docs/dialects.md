[← Docs index](README.md)

# Dialects

```php
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\MariaDb\UuidStorage;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Update;
```

A **dialect** owns how every builder turns into SQL. Builders are thin data carriers; calling `__toString()` is just `Dialect::default()->renderXxx($this)`. To target a specific vendor or version, pass a dialect to `toSql()`:

```php
$query = Select::create()->from('users');

(string) $query;                                // SELECT * FROM `users` — the default dialect
$query->toSql(new PostgresDialect());           // SELECT * FROM "users"
$query->toSql(Dialect::fromDsn('pgsql://h/db')); // SELECT * FROM "users"
```

Code that receives a builder it did not build takes it as a `Statement`, which has `toSql()` and the
list of what to run, `toStatements()`: [Statements](statements.md).

A dialect renders for one version of its engine, from MariaDB 12.3 and PostgreSQL 18, and
`Dialect::fromPdo()` gives the one for the server a connection is open to, at that server's version:
[Versions](#versions).

## Contents

- [Available dialects](#available-dialects)
- [Versions](#versions)
- [Selecting a dialect by DSN](#selecting-a-dialect-by-dsn)
- [Vendor-specific feature gates](#vendor-specific-feature-gates)
- [Null-safe comparison](#null-safe-comparison)
- [UUID simulation](#uuid-simulation)
- [Schema simulation (MariaDB)](#schema-simulation-mariadb)
- [Attached databases (SQLite)](#attached-databases-sqlite)
- [Writing a new dialect](#writing-a-new-dialect)
- [Default dialect singleton](#default-dialect-singleton)

[↑ Back to top](#)

## Available dialects

| Dialect | Identifier quoting | Behaviour |
|---------|-------------------|-----------|
| `DefaultDialect` | backticks (`` ` ``) | Permissive baseline; accepts every feature the builders expose |
| `PostgresDialect` | double quotes (`"`) | PostgreSQL 18 and later; rejects `ON DUPLICATE KEY UPDATE`, a targetless `ON CONFLICT DO UPDATE`, `CREATE VIEW IF NOT EXISTS`, a rename beside another `ALTER TABLE` operation, a constraint's validation beside an operation that is not one, a schema in a table's new name, a column changed between written, stored and virtual, `LOCK` and `ALGORITHM` on an `ALTER TABLE`, `ORDER BY` / `LIMIT` on UPDATE and DELETE, a lock beside `GROUP BY`, `HAVING`, `DISTINCT` or `DISTINCT ON` or on a set operand, `CASCADE` on a concurrent DROP INDEX, a primary key on a virtual generated column, an `ENUM` that names no type and a collation on one that does, a `SET`, an unsigned number and `ON UPDATE CURRENT_TIMESTAMP` on a column, and a character set on a table or a column; renders DDL with PostgreSQL's type names, identity columns and `ALTER COLUMN`, a generated column's change as `SET EXPRESSION`, a changed column without the type or the expression it keeps, and with the `USING` that casts to an enumerated type, and through `toStatements()` an index after its table, a rename in an `ALTER TABLE` of its own, the validations of constraints in another, and a comment in a `COMMENT ON` of its own; casts the first part of `Expr::concat()` and the value of `stringAgg()` to `TEXT`, and gives `extract()` the whole second; reads JSON through a cast to `jsonb`; writes a date and time with its UTC offset, inline and bound |
| `MariaDbDialect` | backticks (`` ` ``) | MariaDB 12.3 and later, with `RETURNING` on UPDATE from 13.0; writes `Update::from()` and `Delete::using()` as its multi-table UPDATE and DELETE, refusing `RETURNING` beside both and `ORDER BY` beside the first; rejects `NULLS [NOT] DISTINCT`, `MERGE`, `LATERAL`, `FULL JOIN`, `CUBE`, `GROUPING SETS`, a window's `GROUPS` frame, `DISTINCT ON`, a lock that names its tables (`OF`), temporary views, `CREATE TYPE`, `SET DEFAULT` on a foreign key, a constraint added `NOT VALID` or validated, a table's rename under `LOCK=NONE`, `LOCK=SHARED` or `ALGORITHM=COPY`, a constraint dropped by its name under the last, `NOT NULL` or a primary key on a generated column, a comment past 1024 characters on a column or 2048 on a table or with a character beyond U+FFFF, a value of an `ENUM` or a `SET` that ends with a space, and an index on an expression, with `NULLS FIRST` / `NULLS LAST`, a `WHERE`, an `INCLUDE` or a method other than a B-tree; renders a `GROUP BY` that is one `ROLLUP` as `WITH ROLLUP`, a share lock as `LOCK IN SHARE MODE`, a concurrent index as `LOCK=NONE`, and a generated column without `NULL`; emulates `NULLS FIRST` / `NULLS LAST`; translates `Insert::onConflict()` → `ON DUPLICATE KEY UPDATE`, `doNothing()` included, `Expr::excluded()` → `VALUES()` and `defaultValues()` → `() VALUES ()`; rejects a constraint as the conflict target; rewrites null-safe operators to `<=>`; writes `Expr::concat()` as `CONCAT()`, `random()` as `RAND()`, `dateAdd()` as `DATE_ADD()` and `stringAgg()` as `GROUP_CONCAT()`, names `cast()`'s types as MariaDB's `CAST` takes them, and moves an aggregate's `filter()` into its argument as a `CASE`, refusing it on a function that might not skip NULL; reads JSON with `JSON_EXTRACT()` and searches it with `JSON_CONTAINS()`; declares `Jsonb` as `JSON` and `TimestampTz` as `TIMESTAMP`; reads a set operand with a `WITH` of its own from a derived table; simulates schemas via name-prefix flattening, or writes each as a database with `SchemaNames::Database`; keeps a UUID in a `BINARY(16)`, or in MariaDB's own `UUID` with `UuidStorage::Native` |
| `SqliteDialect` | backticks (`` ` ``) | SQLite 3.39+, and 3.44+ for an ordered `Expr::stringAgg()`; doubles only the single quote and writes a boolean as `1` / `0`; writes `cast()` to a date or a time, `extract()`, `dateAdd()`, `random()` and `stringAgg()` with SQLite's own functions; reads JSON with `->` and searches it with `json_each()`, refusing a key that holds a double quote; renders set operands bare, one that is a set of its own from a derived table, null-safe operators as `IS` / `IS NOT`, and DDL in SQLite's forms: `INTEGER PRIMARY KEY AUTOINCREMENT`, `NOT NULL` on each column a `PrimaryKey` constraint names, a non-literal `DEFAULT` in parentheses, TRUNCATE as `DELETE FROM`; writes `DELETE ... USING` as `WHERE EXISTS` over its tables; rejects `ON DUPLICATE KEY UPDATE`, a constraint as the conflict target, an upsert after `DEFAULT VALUES`, `ORDER BY` / `LIMIT` on UPDATE and DELETE, `MERGE`, `LATERAL`, `ROLLUP`, `CUBE`, `GROUPING SETS`, `ANY` / `SOME` / `ALL`, `DISTINCT ON`, row locks, `EXCEPT ALL` / `INTERSECT ALL`, sequences, `CREATE TYPE`, schema DDL, an index with `NULLS FIRST` / `NULLS LAST`, an `INCLUDE`, a method other than a B-tree or `concurrently()`, a primary key on a generated column, an `ENUM` and a `SET`, an unsigned number and `ON UPDATE CURRENT_TIMESTAMP` on a column, a character set on a table or a column, a comment on a table or a column, an index inside `CREATE TABLE`, `LOCK` and `ALGORITHM` on an `ALTER TABLE`, and every `ALTER TABLE` but one added, dropped or renamed column or a renamed table, which `toStatements()` gives an index after its table and each operation a statement of its own |

Every dialect quotes each part of a qualified name on its own and doubles its quote character inside
a part, so ``quoteIdentifier('a`b')`` is ``` `a``b` ``` and `quoteIdentifier('t.*')` is `` `t`.* ``. A name
that arrives already quoted is quoted again rather than passed through. `quoteSingleIdentifier()`
quotes one identifier whole instead, dots included, for a name that is never qualified, as an index's
is: `quoteSingleIdentifier('rep.ix')` is `` `rep.ix` ``. Both read [`\.`](names.md) as a dot of the name.

**`SqliteDialect` keeps the backticks**, although SQLite reads the standard double quotes too: it
takes a double-quoted name that matches no column for a string, so a misspelled column would
compare as a constant instead of failing. **It gates nothing on its version.** It renders for SQLite
3.39 and later, where `RIGHT` and `FULL` joins arrived, and an older SQLite rejects what it lacks with
an error of its own: those joins before 3.39, `RETURNING` before 3.35, `UPDATE ... FROM` before 3.33.
The one exception is an ordered `Expr::stringAgg()`: SQLite takes an `ORDER BY` inside an aggregate
from 3.44, and 3.40 rejects it as a syntax error.

[↑ Back to top](#)

## Versions

**`MariaDbDialect` renders for MariaDB 12.3 and later, and `PostgresDialect` for PostgreSQL 18 and
later.** `MINIMUM_VERSION` gives the version a dialect starts at, and an older one is refused as the
dialect is built, not when a statement fails:

```php
MariaDbDialect::MINIMUM_VERSION;  // 12.3
PostgresDialect::MINIMUM_VERSION; // 18

new MariaDbDialect('11.8.9');
// InvalidArgumentException: Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect renders for version 12.3 and later, and 11.8.9 is before it.
```

The 0.19 releases are the last that render for older servers.

A dialect renders for one version of its engine, given to its constructor, and refuses what that
version does not run:

```php
$update = Update::create()->table('users')->set('name', 'x')->returning('id');

$update->toSql(new MariaDbDialect('13.0')); // UPDATE `users` SET `name` = 'x' RETURNING `id`
$update->toSql(new MariaDbDialect('12.3')); // UnsupportedFeatureException: MariaDB supports RETURNING on UPDATE from 13.0, and this dialect renders for 12.3.
```

The version keeps its leading digits and dots and drops the rest, so a server's own report of its
version is taken as it is, and one that does not start with a digit is refused:

```php
new MariaDbDialect('12.3.4-MariaDB-ubu2404')->version; // 12.3.4
new MariaDbDialect('latest');                          // InvalidArgumentException: A dialect's version starts with its digits, such as 12.3; got 'latest'.
```

**A dialect with no version renders for the oldest it takes**, so that what it renders runs on every
server of the engine that the library supports. `versionAtLeast()` compares the version a dialect
renders for, and takes a number that a version leaves out as zero:

```php
new MariaDbDialect('13.1')->versionAtLeast('13.0'); // true
new MariaDbDialect('13')->versionAtLeast('13.0');   // true
new MariaDbDialect()->versionAtLeast('13.0');       // false
new MariaDbDialect()->versionAtLeast('12.3');       // true
```

**`Dialect::fromPdo()` gives the dialect for the server a connection is open to, at that server's
version**, which is the dialect to prepare the connection's statements for. A MariaDB or a PostgreSQL
before the oldest version is refused there, as the application starts:

```php
$pdo = new PDO('sqlite::memory:');

Dialect::fromPdo($pdo);          // SqliteDialect
Dialect::fromPdo($pdo)->version; // 3... — the SQLite library PHP was built with
```

PDO's `mysql` driver connects to MariaDB and to MySQL alike. MariaDB names itself in its version and
gets `MariaDbDialect` for that version. MySQL gets `MariaDbDialect` with no version, as a MySQL version
says nothing about MariaDB's features, so what it renders is for MariaDB 12.3, whatever MySQL takes of
it. There is no MySQL dialect here, and nothing in this library is measured against MySQL. A driver
other than `mysql`, `pgsql` and `sqlite` gets `DefaultDialect`.

[↑ Back to top](#)

## Selecting a dialect by DSN

`Dialect::fromDsn()` mirrors how PDO DSNs identify drivers:

```php
Dialect::fromDsn('mariadb://localhost/app');               // MariaDbDialect
Dialect::fromDsn('mysql://localhost/app');                 // MariaDbDialect
Dialect::fromDsn('postgres://localhost/app');              // PostgresDialect
Dialect::fromDsn('pgsql://localhost/app');                 // PostgresDialect
Dialect::fromDsn('postgresql://localhost/app');            // PostgresDialect
Dialect::fromDsn('sqlite::memory:');                       // SqliteDialect
Dialect::fromDsn('sqlite:/var/lib/app.db');                // SqliteDialect
Dialect::fromDsn('sqlsrv:Server=localhost;Database=app');  // DefaultDialect — an unknown scheme
```

The `version` parameter becomes the dialect's version, and one before the oldest is refused as the
constructor refuses it:

```php
Dialect::fromDsn('mariadb://localhost/app?version=13.1')->version; // 13.1
Dialect::fromDsn('mariadb://localhost/app')->version;              // null
Dialect::fromDsn('postgresql://localhost/app?version=17');
// InvalidArgumentException: Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect renders for version 18 and later, and 17 is before it.
```

A version that does not start with a digit counts as none. Leave it out of a MySQL server's DSN, where
it would be compared with MariaDB's. `sqlite` and `sqlite3` give `SqliteDialect` whatever follows them,
the version included, which it gates nothing on. A PDO DSN carries no version, so a dialect resolved
from one has none; `Dialect::fromPdo()` asks the server.

An unknown scheme falls back to `DefaultDialect` rather than throwing.

[↑ Back to top](#)

## Vendor-specific feature gates

When a builder asks a dialect to render a feature it does not support, the dialect throws `Rak200\SqlBuilder\Dialect\UnsupportedFeatureException` at render time. The gate fires the moment you call `__toString()` / `toSql()` / `prepare()` — not when you call the builder method.

**`supports()` answers before anything renders**, for each `Rak200\SqlBuilder\Dialect\Feature`, at
the dialect's version, and `supportedSince()` gives the version that brings a feature:

```php
$dialect = new MariaDbDialect('12.3');

$dialect->supports(Feature::InsertReturning);       // true
$dialect->supports(Feature::UpdateReturning);       // false
$dialect->supportedSince(Feature::UpdateReturning); // 13.0
$dialect->supportedSince(Feature::LateralJoin);     // false — in no version
```

A `Feature` is a capability that some dialect refuses. The table gives each dialect's answer, with
the version where one brought the feature; a row with no `Feature` is one every dialect renders,
and says how each writes it. A `Feature` that every dialect has come to render stays, deprecated,
until a breaking release removes it, and every dialect supports it. `UpdateFrom` and `DeleteUsing` are
two, since MariaDB writes them as its multi-table UPDATE and DELETE and SQLite writes `DeleteUsing` as
`WHERE EXISTS`; what a dialect still refuses beside them has a `Feature` of its own. The others are
those the oldest MariaDB and PostgreSQL run: `InsertReturning`, `DeleteReturning`, `DeleteAlias`,
`DescendingIndex`, `VirtualGeneratedColumn` and `RenameColumn`.

| Feature | `DefaultDialect` | `PostgresDialect` | `MariaDbDialect` | `SqliteDialect` |
|---------|:-------:|:----------:|:-------:|:------:|
| `INSERT ... ON DUPLICATE KEY UPDATE` — `Feature::OnDuplicateKeyUpdate` | ✅ | ❌ | ✅ | ❌ |
| `INSERT ... ON CONFLICT (...) DO UPDATE` | ✅ | ✅ | ✅ *(translated)* | ✅ |
| `INSERT ... ON CONFLICT (...) DO NOTHING` | ✅ | ✅ | ✅ *(translated)* | ✅ |
| `ON CONFLICT ON CONSTRAINT` (`onConflictConstraint()`) — `Feature::OnConflictConstraint` | ✅ | ✅ | ❌ | ❌ |
| `Expr::excluded()` | ✅ *(as `EXCLUDED.col`)* | ✅ *(as `EXCLUDED.col`)* | ✅ *(as `VALUES(col)`)* | ✅ *(as `EXCLUDED.col`)* |
| `DEFAULT VALUES` (`defaultValues()`) | ✅ | ✅ | ✅ *(as `() VALUES ()`)* | ✅ *(without an upsert)* |
| `onConflictWhere()` — `Feature::OnConflictWhere` | ✅ | ✅ | ❌ | ✅ |
| `ON CONFLICT DO UPDATE` without a target — `Feature::OnConflictUpdateWithoutTarget` | ✅ | ❌ | ✅ *(translated)* | ✅ |
| `RETURNING` on INSERT — `Feature::InsertReturning`, deprecated | ✅ | ✅ | ✅ | ✅ |
| `RETURNING` on UPDATE — `Feature::UpdateReturning` | ✅ | ✅ | ✅ *(from 13.0)* | ✅ |
| `RETURNING` on DELETE — `Feature::DeleteReturning`, deprecated | ✅ | ✅ | ✅ | ✅ |
| An alias on a DELETE of one table — `Feature::DeleteAlias`, deprecated | ✅ | ✅ | ✅ | ✅ |
| `UPDATE ... FROM` (multi-table) — `Feature::UpdateFrom`, deprecated | ✅ | ✅ | ✅ *(as a multi-table UPDATE)* | ✅ |
| `DELETE ... USING` (multi-table) — `Feature::DeleteUsing`, deprecated | ✅ | ✅ | ✅ *(as a multi-table DELETE)* | ✅ *(as `WHERE EXISTS`)* |
| `ORDER BY` / `LIMIT` on UPDATE — `Feature::UpdateOrderByLimit` | ✅ | ❌ | ✅ | ❌ |
| `ORDER BY` / `LIMIT` on DELETE — `Feature::DeleteOrderByLimit` | ✅ | ❌ | ✅ | ❌ |
| `ORDER BY` on a multi-table UPDATE — `Feature::UpdateFromOrderBy` | ✅ | ❌ | ❌ *(runs, with values from the wrong rows)* | ❌ |
| `RETURNING` on a multi-table UPDATE — `Feature::UpdateFromReturning` | ✅ | ✅ | ❌ | ✅ |
| `ORDER BY` / `LIMIT` on a multi-table DELETE — `Feature::DeleteUsingOrderByLimit` | ✅ | ❌ | ✅ | ❌ |
| `RETURNING` on a multi-table DELETE — `Feature::DeleteUsingReturning` | ✅ | ✅ | ❌ | ✅ |
| `MERGE` (SQL:2003) — `Feature::Merge` | ✅ | ✅ | ❌ | ❌ |
| `RETURNING` on MERGE — `Feature::MergeReturning` | ✅ | ✅ | ❌ | ❌ |
| `LATERAL` joins — `Feature::LateralJoin` | ✅ | ✅ | ❌ | ❌ |
| `FULL JOIN` — `Feature::FullJoin` | ✅ | ✅ | ❌ | ✅ |
| `ROLLUP` — `Feature::Rollup` | ✅ | ✅ | ✅ *(as `WITH ROLLUP`)* | ❌ |
| `CUBE` — `Feature::Cube` | ✅ | ✅ | ❌ | ❌ |
| `GROUPING SETS` — `Feature::GroupingSets` | ✅ | ✅ | ❌ | ❌ |
| A `GROUPS` frame, `Window::groups()` — `Feature::GroupsFrame` | ✅ | ✅ | ❌ | ✅ |
| A row lock, `FOR UPDATE` or `FOR SHARE`, waiting or `NOWAIT` — `Feature::RowLocking` | ✅ | ✅ | ✅ *(`FOR SHARE` as `LOCK IN SHARE MODE`)* | ❌ |
| `SKIP LOCKED` on a lock — `Feature::LockSkipLocked` | ✅ | ✅ | ✅ | ❌ |
| A lock on the tables named, `OF` — `Feature::LockOf` | ✅ | ✅ | ❌ | ❌ |
| A lock beside `GROUP BY`, `HAVING` or `DISTINCT` — `Feature::LockWithGrouping` | ✅ | ❌ | ✅ | ❌ |
| A locked operand of `UNION`, `INTERSECT` or `EXCEPT` — `Feature::LockInSetOperation` | ✅ | ❌ | ✅ | ❌ |
| `EXCEPT ALL` — `Feature::ExceptAll` | ✅ | ✅ | ✅ | ❌ |
| `INTERSECT ALL` — `Feature::IntersectAll` | ✅ | ✅ | ✅ | ❌ |
| `DISTINCT ON` — `Feature::DistinctOn` | ✅ | ✅ | ❌ | ❌ |
| `NULLS FIRST` / `NULLS LAST` in `ORDER BY` | ✅ | ✅ | ✅ *(emulated)* | ✅ |
| `OFFSET` without `LIMIT` | ✅ *(after `LIMIT -1`)* | ✅ | ✅ *(after the largest `LIMIT`)* | ✅ *(after `LIMIT -1`)* |
| `Binary::Regexp` | ✅ *(as `REGEXP`)* | ✅ *(as `~`)* | ✅ *(as `REGEXP`)* | ✅ *(as `REGEXP`)* |
| `Expr::contains()`, `startsWith()`, `endsWith()` | ✅ *(with `ESCAPE '!'`)* | ✅ *(with `ESCAPE '!'`)* | ✅ *(with `ESCAPE '!'`)* | ✅ *(with `ESCAPE '!'`)* |
| A LIKE that ignores case (`Expr::ilike()`, `caseInsensitive`) | ✅ *(with `LOWER()`)* | ✅ *(as `ILIKE`)* | ✅ *(with `LOWER()`)* | ✅ *(with `LOWER()`, for ASCII letters)* |
| `Expr::regexp()` | ✅ *(as `REGEXP`)* | ✅ *(as `~`)* | ✅ *(as `REGEXP`, behind `(?-i)`)* | ✅ *(as `REGEXP`)* |
| `Expr::regexp()` ignoring case — `Feature::CaseInsensitiveRegexp` | ✅ *(behind `(?i)`)* | ✅ *(as `~*`)* | ✅ *(behind `(?i)`)* | ❌ |
| `Expr::concat()` | ✅ | ✅ *(the first part cast to `TEXT`)* | ✅ *(as `CONCAT()`)* | ✅ |
| `Expr::cast()` | ✅ | ✅ | ✅ *(as `SIGNED`, `DOUBLE`, `CHAR`, `DATETIME`)* | ✅ *(a date or a time with `DATE()`, `DATETIME()`, `TIME()`)* |
| `Expr::random()` | ✅ *(as `RANDOM()`)* | ✅ *(as `RANDOM()`)* | ✅ *(as `RAND()`)* | ✅ *(scaled from `RANDOM()`)* |
| `Expr::extract()` | ✅ | ✅ *(the second rounded down)* | ✅ | ✅ *(with `STRFTIME()`)* |
| `Expr::dateAdd()` | ✅ *(with `INTERVAL`)* | ✅ *(with `INTERVAL`)* | ✅ *(as `DATE_ADD()`)* | ✅ *(with `DATETIME()`, held to the month's last day)* |
| `Expr::stringAgg()` | ✅ *(as `STRING_AGG()`)* | ✅ *(the value cast to `TEXT`)* | ✅ *(as `GROUP_CONCAT()`)* | ✅ *(as `GROUP_CONCAT()`, ordered from 3.44)* |
| `filter()` on an aggregate | ✅ | ✅ | ✅ *(as a `CASE` in `COUNT`, `SUM`, `AVG`, `MIN`, `MAX`, `stringAgg()`)* | ✅ |
| `Expr::json()` with `path()`, `text()` and `hasKey()`, and `Expr::jsonLength()` | ✅ *(as on PostgreSQL)* | ✅ *(on `jsonb`, through a cast)* | ✅ *(with `JSON_EXTRACT()`)* | ✅ *(with `->`, refusing a key that holds a double quote)* |
| `Expr::jsonContains()` | ✅ *(as `@>`)* | ✅ *(as `@>`)* | ✅ *(as `JSON_CONTAINS()`, which also searches an array inside the array)* | ✅ *(with `json_each()`)* |
| Index inside `CREATE TABLE` / `ALTER TABLE`, or dropped inside `ALTER TABLE` — `Feature::IndexInTable` | ✅ | ❌ | ✅ | ❌ |
| An expression as an index key — `Feature::IndexExpression` | ✅ | ✅ | ❌ *(index a generated column)* | ✅ |
| A descending index key — `Feature::DescendingIndex`, deprecated | ✅ | ✅ | ✅ | ✅ |
| `NULLS FIRST` / `NULLS LAST` on an index key — `Feature::IndexNullsPlacement` | ✅ | ✅ | ❌ | ❌ |
| A partial index, `Index::where()` — `Feature::PartialIndex` | ✅ | ✅ | ❌ | ✅ |
| `INCLUDE` on an index — `Feature::IndexInclude` | ✅ | ✅ | ❌ | ❌ |
| A method other than a B-tree, `Index::using()` — `Feature::NonBTreeIndex` | ✅ | ✅ | ❌ | ❌ |
| `Index::concurrently()` — `Feature::ConcurrentIndex` | ✅ *(`CONCURRENTLY`)* | ✅ *(`CONCURRENTLY`)* | ✅ *(as `LOCK=NONE`)* | ❌ |
| `autoIncrement()` | ✅ | ✅ *(as an identity column)* | ✅ | ✅ *(on the whole primary key)* |
| `modifyColumn()` — `Feature::ModifyColumn` | ✅ | ✅ *(as `ALTER COLUMN`)* | ✅ | ❌ |
| A stored generated column, `Column::generatedAs(…, stored: true)` | ✅ | ✅ | ✅ | ✅ |
| A virtual generated column, `Column::generatedAs()` — `Feature::VirtualGeneratedColumn`, deprecated | ✅ | ✅ | ✅ | ✅ |
| A generated column's expression changed by `modifyColumn()` — `Feature::ModifyGeneratedColumn` | ✅ | ✅ *(as `SET EXPRESSION`)* | ✅ | ❌ |
| `renameColumn()` — `Feature::RenameColumn`, deprecated | ✅ | ✅ | ✅ | ✅ |
| A rename beside another `ALTER TABLE` operation — `Feature::RenameWithOtherChanges` | ✅ | ❌ | ✅ *(a column's, except beside a change to that column; `toStatements()` gives such a change, and a table's rename, an ALTER TABLE of its own)* | ❌ |
| A foreign key dropped and added again by its name in one `ALTER TABLE` — `Feature::RedefineForeignKey` | ✅ | ✅ | ✅ *(dropped by its definition; by its name alone, `toStatements()` gives the key added an ALTER TABLE of its own)* | ❌ |
| A constraint added without checking the rows, `notValid()`, and checked later, `validateConstraint()` — `Feature::NotValidConstraint` | ✅ | ✅ *(checked in an `ALTER TABLE` of its own, through `toStatements()`)* | ❌ | ❌ |
| How much an `ALTER TABLE` may lock its table and work on it, `lock()` and `algorithm()` — `Feature::AlterLockAlgorithm` | ✅ | ❌ | ✅ | ❌ |
| An `ENUM` or a `SET`, `Column::values()` — `Feature::EnumColumn` | ✅ | ❌ *(an `ENUM` names its type, with `enumType()`)* | ✅ | ❌ |
| An unsigned number, `Column::unsigned()` — `Feature::UnsignedColumn` | ✅ | ❌ | ✅ | ❌ |
| A column's character set, `Column::charset()` — `Feature::ColumnCharset` | ✅ | ❌ | ✅ | ❌ |
| A table's default character set and collation, `Table::charset()` — `Feature::TableCharset` | ✅ | ❌ | ✅ | ❌ |
| A column's collation, `Column::collation()` | ✅ | ✅ *(changed with its type)* | ✅ | ✅ |
| `ON UPDATE CURRENT_TIMESTAMP`, `Column::onUpdateCurrentTimestamp()` — `Feature::OnUpdateCurrentTimestamp` | ✅ | ❌ | ✅ | ❌ |
| A comment on a table or a column, `comment()` — `Feature::Comments` | ✅ | ✅ *(as `COMMENT ON`, through `toStatements()`)* | ✅ *(up to 1024 characters on a column and 2048 on a table, none beyond U+FFFF)* | ❌ |
| A comment inside `CREATE TABLE`, `ALTER TABLE` or a column definition — `Feature::CommentInTable` | ✅ | ❌ | ✅ | ❌ |
| `SET DEFAULT` on a foreign key — `Feature::ForeignKeySetDefault` | ✅ | ✅ | ❌ | ✅ |
| `NULLS [NOT] DISTINCT` on UNIQUE — `Feature::NullsDistinct` | ✅ | ✅ | ❌ | ❌ |
| `CREATE VIEW IF NOT EXISTS` — `Feature::ViewIfNotExists` | ✅ | ❌ | ✅ | ✅ |
| `CREATE TEMPORARY VIEW` — `Feature::TemporaryView` | ✅ | ✅ | ❌ | ✅ |
| `SCHEMA` DDL (CREATE/DROP/ALTER) — `Feature::Schemas` | ✅ | ✅ | ❌ *(a prefix, or a database)* | ❌ *(an attached database)* |
| `Sequence::nextVal()` — `Feature::Sequences` | ✅ *(`NEXT VALUE FOR`)* | ✅ *(`nextval()`)* | ✅ *(`NEXT VALUE FOR`)* | ❌ |
| `Sequence::noCache()` — `Feature::Sequences` | ✅ *(`NO CACHE`)* | ✅ *(`CACHE 1`)* | ✅ *(`NOCACHE`)* | ❌ |
| `Sequence::noCycle()` — `Feature::Sequences` | ✅ *(`NO CYCLE`)* | ✅ *(`NO CYCLE`)* | ✅ *(`NOCYCLE`)* | ❌ |
| `CASCADE` / `RESTRICT` on `DROP SEQUENCE` — `Feature::DropSequenceCascade` | ✅ | ✅ | ❌ | ❌ |
| `CREATE`, `ALTER` and `DROP TYPE` of an enumerated type — `Feature::EnumTypes` | ✅ | ✅ | ❌ | ❌ |
| `GRANT` and `REVOKE` — `Feature::Privileges` | ✅ | ✅ | ✅ | ❌ |
| Privileges on every table of a schema, `onAllTables()` — `Feature::AllTablesPrivileges` | ✅ | ✅ | ❌ *(but with `SchemaNames::Database`)* | ❌ |
| Privileges on a schema's future tables, `onFutureTables()` — `Feature::FutureTablesPrivileges` | ✅ | ✅ *(as `ALTER DEFAULT PRIVILEGES`)* | ❌ | ❌ |
| Privileges on a schema itself, `onSchema()` — `Feature::SchemaPrivileges` | ✅ | ✅ | ❌ | ❌ |
| Privileges on sequences, `onSequence()`, `onAllSequences()` and `onFutureSequences()` — `Feature::SequencePrivileges` | ✅ | ✅ | ❌ *(granted as a table, with `on()`)* | ❌ |
| `Privilege::Truncate` — `Feature::TruncatePrivilege` | ✅ | ✅ | ❌ | ❌ |
| `Privilege::Create` on a table, `Alter`, `Drop`, `Index`, `CreateView` and `ShowView` — `Feature::DefinitionPrivileges` | ✅ | ❌ | ✅ | ❌ |
| `Privilege::All` on columns — `Feature::AllPrivilegesOnColumns` | ✅ | ✅ | ❌ | ❌ |
| The grant option of some privileges alone, `grantOptionOnly()` on any but `Privilege::All` — `Feature::GrantOptionPerPrivilege` | ✅ | ✅ | ❌ | ❌ |
| `Privilege::All` and the grant option in one `REVOKE` — `Feature::RevokeAllWithGrantOption` | ✅ | ✅ | ❌ *(as two, through `toStatements()`)* | ❌ |
| `CASCADE` on a `REVOKE` — `Feature::RevokeCascade` | ✅ | ✅ | ❌ | ❌ |
| A host in a user's name, `to('app', 'localhost')` — `Feature::UserHost` | ✅ | ❌ | ✅ | ❌ |

**A version in the table is the first release measured to run the feature**: MariaDB 12.3 rejects
`RETURNING` on UPDATE, and 13.0 and 13.1 run it. Where a cell names none, the answer is the same on every
version the dialect takes. The pipeline's database job runs on the oldest of each engine, MariaDB 12.3
and PostgreSQL 18, with the dialect `fromPdo()` gives for it, and the test suite renders a statement for
each `Feature` on every dialect, so that the table, the dialects' answers and the renderers cannot
disagree.

**MariaDB takes three pairs of operations only as two statements**, or takes them in one and gets it
wrong. `toStatements()` gives the second an `ALTER TABLE` of its own, and `toSql()` refuses the two:

- **A foreign key dropped by its name alone and added again by it.** `DROP CONSTRAINT` and an added
  key of the same name fail together with error 1826. Beside `DROP FOREIGN KEY`, which the constraint
  itself renders where `dropConstraint()` is given it, MariaDB takes both.
- **A `CHECK` added by the name of a foreign key given to `dropConstraint()`.** MariaDB refuses the two
  with the same error. After a drop that gives the name alone the `CHECK` is not split: a `CHECK` changed
  by its name runs in one statement, which leaves the table the one it had where a row breaks the new
  one. Where the name was a foreign key's, MariaDB refuses that statement, so give `dropConstraint()` the
  key itself.
- **A change to a column, or its drop, beside its rename.** MariaDB reports the column unknown, by
  either name and in either order.
- **A table's rename beside any other operation.** MariaDB runs it, but where the statement copies the
  table it drops the table's foreign keys without a word
  ([MDEV-25885](https://jira.mariadb.org/browse/MDEV-25885), open), and which statement copies it depends
  on the table. The rename runs last ([DDL](ddl.md#alter-table)).

**MariaDB's `WITH ROLLUP` covers the whole `GROUP BY`**, so a `ROLLUP` renders that way only when it is the entire clause and its items are plain expressions, and never beside `ORDER BY`, which MariaDB refuses (*Incorrect usage of CUBE/ROLLUP and ORDER BY*). **`NULLS FIRST` and `NULLS LAST` are emulated** by sorting on `expr IS NULL` first, `DESC` or `ASC`, so under `prepare()` a value in the expression binds twice. **A `FULL JOIN` is refused rather than rendered**: MariaDB has no full outer join and reads `FULL` as an alias for the table before it, so `a FULL JOIN b USING (id)` runs as an inner join and returns its rows without an error ([MDEV-13648](https://jira.mariadb.org/browse/MDEV-13648) tracks the join). **`SET DEFAULT` on a foreign key is refused for the same reason**: MariaDB creates the constraint with no error and no warning, and records `RESTRICT`. The rest of the MariaDB column was measured by executing each feature against MariaDB 12.3 and 13.1. **The PostgreSQL dialect refuses what PostgreSQL 18 and 19 reject**: `DO UPDATE` without a conflict target, `IF NOT EXISTS` on a view, where `orReplace()` is its form, a rename that is not the one operation of its `ALTER TABLE`, and `ORDER BY` or `LIMIT` on UPDATE and DELETE. A targetless `DO NOTHING` stays, as PostgreSQL accepts it.

**Row locks were measured on MariaDB 12.3 and 13.1 and PostgreSQL 18 and 19.** MariaDB parses no
`FOR SHARE`, and has `LOCK IN SHARE MODE` in its place, rejects `OF`, and takes a lock only after
`LIMIT`, which is where every dialect writes it. PostgreSQL rejects a lock on a query with `GROUP BY`,
`HAVING` or `DISTINCT`, and on an operand of a set operation, which its dialect refuses; beside an
aggregate or a window function, on the nullable side of an outer join, and over a derived table that
groups or is a set operation, it reports the error itself. `NOWAIT` runs on every engine that locks
rows, so it has no `Feature` of its own.

**`EXCEPT ALL` and `INTERSECT ALL` were measured on the same servers and on SQLite 3.40, 3.46 and
3.54**, with rows repeated on both sides. SQLite rejects both. MariaDB and PostgreSQL give
`INTERSECT ALL` precedence over `UNION` and `EXCEPT` as they give it `INTERSECT`, so every dialect but
SQLite's puts the running result in parentheses before either.

**`DISTINCT ON` was measured on PostgreSQL 18 and 19, MariaDB 12.3 and 13.1 and SQLite 3.40 and 3.54.**
MariaDB and SQLite reject it as a syntax error, and run the `ROW_NUMBER()` form their refusal names
with the same rows. PostgreSQL rejects `DISTINCT` beside it, in either order, and a lock beside it,
which its dialect refuses, and an ORDER BY that does not start with its expressions, which it
reports itself, as it matches a qualified column with an unqualified one and a position with the
column at it.

**A `GROUPS` frame was measured on MariaDB 12.3 and 13.1, PostgreSQL 18 and 19 and SQLite 3.40 and
3.46.** MariaDB rejects it as a syntax error, and runs the `DENSE_RANK()` form its refusal names, which
gives the sums PostgreSQL gives both ([Expressions](expressions.md#window-functions-over)).

**The portable functions were measured on MariaDB 12.3 and 13.1, PostgreSQL 18 and 19 and SQLite 3.40,
3.46 and 3.54**, and the test suite runs each of them on every engine. MariaDB reads `||` as a
logical OR, and rejects `BIGINT`, `DOUBLE PRECISION`, `TEXT` and `TIMESTAMP` in a `CAST`, a bound
`SEPARATOR` and `FILTER` as syntax errors. PostgreSQL rejects `||` between two operands neither of
which is text, `STRING_AGG()` of an integer, and an `EXTRACT()` or a date sum on text it cannot
type. SQLite has no `EXTRACT`, reads a `CAST` to `DATE` as a number, carries a month that runs past
its end into the next, and gives an integer from `RANDOM()`. What each engine makes of the values
it is given is in [Expressions](expressions.md#portable-functions).

**The multi-table writes were measured on MariaDB 12.3 and 13.1, PostgreSQL 18 and 19 and SQLite 3.40,
3.46 and 3.54.** MariaDB's multi-table UPDATE and DELETE each take an alias and a `LIMIT`, which counts
rows of the join, and neither takes `RETURNING`. MariaDB sorts the DELETE, and runs a sorted UPDATE too,
but whether its rows come out right depends on the plan MariaDB picks: sorted on a column of the other
table, the UPDATE set each row from the last row the join read
([MDEV-41585](https://jira.mariadb.org/browse/MDEV-41585), open). Sorted on the target's own columns
it came out right, but an `ORDER BY` does not say which table it reads, so the dialect refuses every
one. Unqualified, a column the UPDATE sets that two of its tables share is ambiguous to MariaDB (error
1052), and PostgreSQL and SQLite refuse it qualified, which is why only the MariaDB dialect qualifies
it. SQLite runs the `WHERE EXISTS` form with an alias and without, over two tables
and with no WHERE, and deletes the rows PostgreSQL's `USING` deletes.

**The SQLite column was measured on SQLite 3.40, 3.46 and 3.54**, and the SQLite dialect refuses
what the oldest of them rejects. `ORDER BY` and `LIMIT` on UPDATE and DELETE are refused although
the two Debian builds accept them: they exist only where SQLite was compiled with
`SQLITE_ENABLE_UPDATE_DELETE_LIMIT`, which Alpine's 3.54 was not, so a statement that ran on one
machine would fail on the next. 3.54 also adds and drops a `CHECK` constraint through
`ALTER TABLE`, which the dialect refuses with the rest of `ADD` and `DROP CONSTRAINT`.
`autoIncrement()` is refused on a column that is not the whole primary key, which SQLite rejects,
and beside a default, which SQLite ignores. `REGEXP` renders, and runs only where the application
has registered a `regexp()` function: SQLite parses the operator and implements nothing behind it.
So the dialect refuses a `regexp()` that ignores case, which only that function can express.

[↑ Back to top](#)

## Null-safe comparison

`Binary::NullSafeEq` and `Binary::NullSafeNe` render as `IS NOT DISTINCT FROM` / `IS DISTINCT FROM` on the default and Postgres dialects (SQL standard). The MariaDB dialect rewrites them to the native spaceship operator, and the SQLite dialect to `IS` and `IS NOT`, which SQLite takes between any two values:

```php
Expr::binary('a', Binary::NullSafeEq, null);
// default:    (`a` IS NOT DISTINCT FROM NULL)
// PostgreSQL: ("a" IS NOT DISTINCT FROM NULL)
// MariaDB:    (`a` <=> NULL)
// SQLite:     (`a` IS NULL)

Expr::binary('a', Binary::NullSafeNe, 1);
// default:    (`a` IS DISTINCT FROM 1)
// PostgreSQL: ("a" IS DISTINCT FROM 1)
// MariaDB:    NOT (`a` <=> 1)
// SQLite:     (`a` IS NOT 1)
```

On SQLite a boolean renders as `1` or `0`, the values SQLite stores for it, so `Expr::binary('a', Binary::NullSafeEq, true)` is `` (`a` IS 1) ``. `TRUE` on the right of `IS` asks whether the left side is true rather than whether it equals 1, and would match a stored 5.

[↑ Back to top](#)

## UUID simulation

`DataType::Uuid` and the `Expr::uuid()` / `Expr::uuidColumn()` wrappers render differently per dialect:

| Aspect | Default / Postgres | MariaDB / MySQL | SQLite |
|--------|-------------------|-----------------|--------|
| Column type | `UUID` | `BINARY(16)` | `TEXT` |
| `Expr::uuid('550e8400-…')` | `'550e8400-…'` (Postgres adds `::uuid` cast on literals/parameters) | `UNHEX(REPLACE('550e8400-…', '-', ''))` | `'550e8400-…'` |
| `Expr::uuid('not-a-uuid')` | written as given, and PostgreSQL refuses it | [refused](#text-that-is-not-a-uuid) | written as given |
| `Expr::uuid(Expr::ref('id'))` | `` `id` `` (no cast on column refs) | ``UNHEX(REPLACE(`id`, '-', ''))`` | `` `id` `` |
| `Expr::uuidColumn('id')` | `` `id` `` | `` LOWER(INSERT(… HEX(`id`) …)) AS `id` `` (the alias, or the column's own name, after the call) | `` `id` `` |

SQLite keeps a UUID as the text it was given. Its column is `TEXT` rather than `UUID` because SQLite reads a type it does not know as numeric, and would store a UUID of 32 decimal digits as a float.

Postgres adds the `::uuid` cast only when it's needed (literal / parameter contexts where Postgres can't infer the type). For example:

```php
Insert::create()->into('users')->columns('id')->values(Expr::uuid('550e8400-e29b-41d4-a716-446655440000'));
// PostgreSQL: INSERT INTO "users" ("id") VALUES ('550e8400-e29b-41d4-a716-446655440000'::uuid)
// MariaDB:    INSERT INTO `users` (`id`) VALUES (UNHEX(REPLACE('550e8400-e29b-41d4-a716-446655440000', '-', '')))
```

On MariaDB the table shows the default, and [its own `UUID` type](#mariadbs-own-uuid-type) is an option. The conversion uses functions every MariaDB and MySQL has. MariaDB has no `UUID_TO_BIN()` or `BIN_TO_UUID()`, which are MySQL's ([MDEV-15854](https://jira.mariadb.org/browse/MDEV-15854)). The bytes are the ones `UUID_TO_BIN()` writes without its swap flag, so a column that either one filled reads back the same. Reading back, `HEX()` gives the 32 digits and `INSERT()` restores the hyphens, in lower case:

```sql
LOWER(INSERT(INSERT(INSERT(INSERT(HEX(`id`), 9, 0, '-'), 14, 0, '-'), 19, 0, '-'), 24, 0, '-')) AS `id`
```

A projected UUID column keeps a name on MariaDB, as it does unwrapped on the other dialects: the wrapper's alias, else the column's alias, else the last part of the column's name.

### Text that is not a UUID

**The MariaDB dialect refuses a value in `Expr::uuid()` that is not a UUID**, with `InvalidArgumentException`. `UNHEX()` raises no error for one. The server would store NULL for `not-a-uuid`, and `550e8400-e29b-41d4-0000-000000000000` for `550e8400-e29b-41d4`, even in a primary key. MariaDB's own type stores neither, but a search for either finds nothing, and raises no error.

```php
$text = '550e8400-e29b-41d4';

Select::create()->from('users')->where(Expr::eq('id', Expr::uuid($text)))->prepare(new MariaDbDialect());
// InvalidArgumentException: The value in Expr::uuid() is not a UUID, which is 32 hexadecimal digits with or without hyphens between them; MariaDB can read any other text as NULL or as another UUID, without an error.
```

- **A UUID is 32 hexadecimal digits**, in upper or lower case, with hyphens anywhere between them or with none. NULL stays NULL.
- **A literal is checked as it is written**, and a parameter's value when the statement is prepared and each time `bind()` gives it another.
- **A column or any other expression is not checked**, as only the server knows its value.

PostgreSQL refuses such a text itself, when the statement runs, and takes a UUID in braces as well. SQLite and the default dialect write the text as it was given.

A search is no exception: one by an id from a request throws on both engines when the text is not a UUID, on PostgreSQL as PDO's exception. Check the text first where the answer should be that there is no such row.

### MariaDB's own UUID type

**With `UuidStorage::Native` a UUID is kept in MariaDB's own `UUID` type**, which takes the text and gives it back. The default, `UuidStorage::Binary`, is the `BINARY(16)` above:

```php
$native = new MariaDbDialect(uuids: UuidStorage::Native);

Column::create('id', DataType::Uuid)->nullable(false)->primaryKey()->toSql($native);
// `id` UUID NOT NULL PRIMARY KEY

Select::create()->select(Expr::uuidColumn('id'), 'name')->from('users')
    ->where(Expr::eq('id', Expr::uuid('550e8400-e29b-41d4-a716-446655440000')))
    ->toSql($native);
// SELECT `id`, `name` FROM `users` WHERE (`id` = CAST('550e8400-e29b-41d4-a716-446655440000' AS UUID))
```

A query written without the wrappers, in another program or in a client, finds and shows a UUID in such a column too. `Dialect::fromPdo()` gives the dialect of the bytes, and `new MariaDbDialect(Dialect::fromPdo($pdo)->version, uuids: UuidStorage::Native)` is the other, for the same server.

**`Native` suits a new database whose ids are UUIDs of versions 1 to 7.** Stay with `Binary` in these cases:

- **The columns are `BINARY(16)`, and stay so.** The SQL of `Native` cannot write to one, and a search by it reads every row.
- **Ids can have a version digit of 8 or more.** UUIDs of version 8 do, and so does half of what is no UUID, such as a ULID or 16 random bytes. The type refuses such an id where its fourth group starts with `01` to `80` ([MDEV-41149](https://jira.mariadb.org/browse/MDEV-41149)): one in 64 UUIDs of version 8, and one in four ULIDs.
- **The program reads ids of versions 1 to 5 in order.** The type sorts them from the last group to the first, and `<` and `>` follow it. `BINARY(16)` and PostgreSQL sort them as their text, as all three do from version 6 on.

A foreign key needs the same type on both sides. MariaDB makes one between a `BINARY(16)` and a `UUID`, and then refuses an id of versions 1 to 5 that the other side has, with error 1452.

**`modifyColumn()` turns a `BINARY(16)` into a `UUID`.** Before that, look for the ids that the type would change into others, which MariaDB does without an error ([MDEV-42346](https://jira.mariadb.org/browse/MDEV-42346)). If this query finds a row, the column has to stay as it is:

```php
Select::create()->select(Expr::uuidColumn('id'))->from('users')
    ->where(Expr::raw('ORD(SUBSTR(id, 7, 1)) >= 128 AND ORD(SUBSTR(id, 9, 1)) BETWEEN 1 AND 128'))
    ->prepare(new MariaDbDialect());
```

MariaDB changes no column that a foreign key is on, so the key is dropped first and added with the last change. Each change [copies its table](ddl.md#changing-a-table-in-use--lock-and-algorithm):

```php
$key = ForeignKey::create('orders_user_fk')->columns(['user_id'])->references('users', ['id']);

Table::alter('orders')->dropConstraint($key)->toSql($native);
// ALTER TABLE `orders` DROP FOREIGN KEY `orders_user_fk`

Table::alter('users')->modifyColumn(Column::create('id', DataType::Uuid)->nullable(false))->toSql($native);
// ALTER TABLE `users` MODIFY COLUMN `id` UUID NOT NULL

Table::alter('orders')->modifyColumn(Column::create('user_id', DataType::Uuid)->nullable(false))->constraint($key)->toSql($native);
// ALTER TABLE `orders` MODIFY COLUMN `user_id` UUID NOT NULL, ADD CONSTRAINT `orders_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
```

**Change the columns first, and the program's dialect after them.** The SQL of `Binary` writes, finds and reads a `UUID` column too. The same statements with the dialect of the bytes take the columns back.

[↑ Back to top](#)

## Schema simulation (MariaDB)

MariaDB has no schema namespace independent of the database. The dialect flattens any `schema.table` reference to `schema_table`, and leaves an [escaped dot](names.md) in the name:

```php
Select::create()->from('reporting.events')->toSql(new MariaDbDialect());
// SELECT * FROM `reporting_events`

Expr::ref('reporting.events.id')->toSql(new MariaDbDialect());
// `reporting_events`.`id`

Table::alter('reporting.events')->renameTo('activities')->toSql(new MariaDbDialect());
// ALTER TABLE `reporting_events` RENAME TO `reporting_activities`
```

**A table renamed by a name without a schema stays in its own**, as PostgreSQL keeps it, so the rest of the builder finds it as `reporting.activities`. A new name with a schema moves the table under that one's prefix; the PostgreSQL and SQLite dialects refuse one. To take a table out of every schema, alter it by its flattened name, `reporting_events`, which has none to keep.

Schema-level DDL (`CREATE SCHEMA reporting`) is rejected with `UnsupportedFeatureException` — the simulation is a naming convention for tables, not a physical schema.

Two `Dialect` hooks drive this and are available for any dialect to override:

```php
new MariaDbDialect()->resolveTableName('reporting.events');           // reporting_events
new PostgresDialect()->resolveTableName('reporting.events');          // reporting.events
new MariaDbDialect()->resolveColumnReference('reporting.events.id');  // reporting_events.id
new PostgresDialect()->resolveColumnReference('reporting.events.id'); // reporting.events.id
```

### A schema as a database

**With `SchemaNames::Database` the schema is a database**, and `schema.table` is written as it is given. The default, `SchemaNames::Prefix`, is the simulation above:

```php
$insert = Insert::create()->into('app_history.migrations')->columns('version')->values('1');

$insert->toSql(new MariaDbDialect());
// INSERT INTO `app_history_migrations` (`version`) VALUES ('1')

$history = new MariaDbDialect(schemas: SchemaNames::Database);
$insert->toSql($history);
// INSERT INTO `app_history`.`migrations` (`version`) VALUES ('1')

Table::alter('app_history.migrations')->renameTo('applied')->toSql($history);
// ALTER TABLE `app_history`.`migrations` RENAME TO `app_history`.`applied`
```

A database of its own keeps a table from a user: rights on `app.*` reach every table of `app`, and none of `app_history`. A program can use both, as the dialect goes to each `toSql()` and `prepare()`. `Dialect::fromPdo()` gives the one with the prefix, and `new MariaDbDialect(Dialect::fromPdo($pdo)->version, SchemaNames::Database)` is the other, for the same server.

- **A new name without a schema keeps the table in its database.** MariaDB alone would move it to the current one.
- **A foreign key that names its table without a schema references one in its own table's database**, not in the current one. That is how MariaDB reads the name.
- **The database has to exist.** `Schema` DDL is rejected here too: MariaDB's `DROP SCHEMA` drops a database with every table in it, where PostgreSQL's refuses one that is not empty.
- **An alias on the target of a [multi-table DELETE](delete.md#multi-table-delete) needs a current database.** On a connection that has none, MariaDB rejects the alias with error 1046, and takes the target by its own name.

[↑ Back to top](#)

## Attached databases (SQLite)

A schema on SQLite is a database attached to the connection, `ATTACH DATABASE 'reports.db' AS rep`, and a qualified name reaches into it. The SQLite dialect passes a `schema.table` name through, and moves an index's schema from its table to the index name, where SQLite takes it:

```php
Select::create()->from('rep.events')->toSql(new SqliteDialect());
// SELECT * FROM `rep`.`events`

Index::create('ix_kind')->table('rep.events')->columns(['kind'])->toSql(new SqliteDialect());
// CREATE INDEX `rep`.`ix_kind` ON `events` (`kind`)
```

Schema DDL is refused, as attaching a database is not a statement any builder renders. A foreign key's parent and a table's new name are refused with a schema: SQLite keeps a foreign key inside one database, and renames a table inside its own.

[↑ Back to top](#)

## Writing a new dialect

Adding support for a new vendor is additive — no need to touch any builder.

1. Create `src/Dialect/<Vendor>/<Vendor>Dialect.php` extending `DefaultDialect` (or another existing dialect). Override `supportedSince()` with the dialect's answer for each `Feature` it refuses, `false`, or gains in a version, that version. Set `MINIMUM_VERSION` to the oldest version it renders for: the constructor refuses an older one, and a dialect with no version renders for that one. Left null, it takes any version, and with none it refuses every feature a version brings.
2. If the vendor uses different identifier quoting or string escaping, override `quoteIdentifier()`, `quoteSingleIdentifier()` and `quoteValue()` on the dialect itself, the first two through `quoteParts()` and `quotePart()`, which take the quote character and read an [escaped dot](names.md); `columnType()` if it names column types differently, and `dateTimeLiteral()` if it writes a date and time differently, as `PostgresDialect` does.
3. For each component whose rendering deviates, create a renderer in `src/Dialect/<Vendor>/Renderer/` extending the matching default renderer, then override the protected `xxxRenderer()` accessor on the dialect to wire it in. A renderer that gates on a version asks `$this->dialect->supports()`, and refuses with `UnsupportedFeatureException::forVersion()`, whose message names the version that brings the feature and the dialect's own.
4. Add unit tests under `tests/Unit/Dialect/` — both vendor-specific assertions and a dialect-propagation case to make sure nested expressions inherit the dialect — and the dialect to `FeatureTest`, which fails where its answers and its renderers disagree.
5. Register the scheme in `DsnParser::resolve()` for `Dialect::fromDsn()`, and the PDO driver's name in `Dialect::fromPdo()`.

[Renderers](renderers.md) has the composition model: every renderer, the accessor that wires it in, and what each engine overrides.

[↑ Back to top](#)

## Default dialect singleton

`Dialect::default()` returns a process-wide singleton — the same instance every time. `__toString()` on every builder uses it. To avoid mutating the singleton when running prepared statements, call `withBinder()` (which clones the dialect and resets renderer caches on the clone). End users typically don't call this directly — `prepare()` does.

[↑ Back to top](#)
