[← Docs index](README.md)

# Dialects

```php
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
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

A dialect renders for one version of its engine, and `Dialect::fromPdo()` gives the one for the server
a connection is open to, at that server's version: [Versions](#versions).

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
| `PostgresDialect` | double quotes (`"`) | PostgreSQL, at the version it is given: `MERGE` and `NULLS [NOT] DISTINCT` from 15, `RETURNING` on MERGE and a change to a generated column's expression from 17, and a virtual generated column from 18, none of them without a version; rejects `ON DUPLICATE KEY UPDATE`, a targetless `ON CONFLICT DO UPDATE`, `CREATE VIEW IF NOT EXISTS`, a rename beside another `ALTER TABLE` operation, a constraint's validation beside an operation that is not one, a schema in a table's new name, a column changed between written, stored and virtual, `LOCK` and `ALGORITHM` on an `ALTER TABLE`, `ORDER BY` / `LIMIT` on UPDATE and DELETE, a lock beside `GROUP BY`, `HAVING`, `DISTINCT` or `DISTINCT ON` or on a set operand, `CASCADE` on a concurrent DROP INDEX, a primary key on a virtual generated column, an `ENUM` and a `SET`, an unsigned number and `ON UPDATE CURRENT_TIMESTAMP` on a column, and a character set on a table or a column; renders DDL with PostgreSQL's type names, identity columns and `ALTER COLUMN`, a generated column's change as `SET EXPRESSION`, a changed column without the type or the expression it keeps, and through `toStatements()` an index after its table, a rename in an `ALTER TABLE` of its own, the validations of constraints in another, and a comment in a `COMMENT ON` of its own; casts the first part of `Expr::concat()` and the value of `stringAgg()` to `TEXT`, and gives `extract()` the whole second; reads JSON through a cast to `jsonb`; writes a date and time with its UTC offset, inline and bound |
| `Postgres15Dialect` | double quotes (`"`) | A preset: `PostgresDialect` for 15, or for the later version it is given |
| `MariaDbDialect` | backticks (`` ` ``) | MariaDB, at the version it is given: `RETURNING` on DELETE from 10.0.5, on INSERT from 10.5 and on UPDATE from 13.0, an alias on DELETE from 11.6, `SKIP LOCKED` from 10.6, `EXCEPT ALL`, `INTERSECT ALL` and `RENAME COLUMN` from 10.5, a descending index key from 10.8, and `ORDER BY` / `LIMIT` on a multi-table DELETE from 11.8, none of them without a version; writes `Update::from()` and `Delete::using()` as its multi-table UPDATE and DELETE, refusing `RETURNING` beside both and `ORDER BY` beside the first; rejects `NULLS [NOT] DISTINCT`, `MERGE`, `LATERAL`, `FULL JOIN`, `CUBE`, `GROUPING SETS`, a window's `GROUPS` frame, `DISTINCT ON`, a lock that names its tables (`OF`), temporary views, `SET DEFAULT` on a foreign key, a constraint added `NOT VALID` or validated, a table's rename under `LOCK=NONE`, `LOCK=SHARED` or `ALGORITHM=COPY`, a constraint dropped by its name under the last, `NOT NULL` or a primary key on a generated column, a comment past 1024 characters on a column or 2048 on a table or with a character beyond U+FFFF, a value of an `ENUM` or a `SET` that ends with a space, and an index on an expression, with `NULLS FIRST` / `NULLS LAST`, a `WHERE`, an `INCLUDE` or a method other than a B-tree; renders a `GROUP BY` that is one `ROLLUP` as `WITH ROLLUP`, a share lock as `LOCK IN SHARE MODE`, a concurrent index as `LOCK=NONE`, and a generated column without `NULL`; emulates `NULLS FIRST` / `NULLS LAST`; translates `Insert::onConflict()` → `ON DUPLICATE KEY UPDATE`, `doNothing()` included, `Expr::excluded()` → `VALUES()` and `defaultValues()` → `() VALUES ()`; rejects a constraint as the conflict target; rewrites null-safe operators to `<=>`; writes `Expr::concat()` as `CONCAT()`, `random()` as `RAND()`, `dateAdd()` as `DATE_ADD()` and `stringAgg()` as `GROUP_CONCAT()`, names `cast()`'s types as MariaDB's `CAST` takes them, and moves an aggregate's `filter()` into its argument as a `CASE`, refusing it on a function that might not skip NULL; reads JSON with `JSON_EXTRACT()` and searches it with `JSON_CONTAINS()`; declares `Jsonb` as `JSON` and `TimestampTz` as `TIMESTAMP`; reads a set operand with a `WITH` of its own from a derived table; simulates schemas via name-prefix flattening, or writes each as a database with `SchemaNames::Database` |
| `MariaDb105Dialect` | backticks (`` ` ``) | A preset: `MariaDbDialect` for 10.5, or for the later version it is given |
| `SqliteDialect` | backticks (`` ` ``) | SQLite 3.39+, and 3.44+ for an ordered `Expr::stringAgg()`; doubles only the single quote and writes a boolean as `1` / `0`; writes `cast()` to a date or a time, `extract()`, `dateAdd()`, `random()` and `stringAgg()` with SQLite's own functions; reads JSON with `->` and searches it with `json_each()`, refusing a key that holds a double quote; renders set operands bare, one that is a set of its own from a derived table, null-safe operators as `IS` / `IS NOT`, and DDL in SQLite's forms: `INTEGER PRIMARY KEY AUTOINCREMENT`, `NOT NULL` on each column a `PrimaryKey` constraint names, a non-literal `DEFAULT` in parentheses, TRUNCATE as `DELETE FROM`; writes `DELETE ... USING` as `WHERE EXISTS` over its tables; rejects `ON DUPLICATE KEY UPDATE`, a constraint as the conflict target, an upsert after `DEFAULT VALUES`, `ORDER BY` / `LIMIT` on UPDATE and DELETE, `MERGE`, `LATERAL`, `ROLLUP`, `CUBE`, `GROUPING SETS`, `ANY` / `SOME` / `ALL`, `DISTINCT ON`, row locks, `EXCEPT ALL` / `INTERSECT ALL`, sequences, schema DDL, an index with `NULLS FIRST` / `NULLS LAST`, an `INCLUDE`, a method other than a B-tree or `concurrently()`, a primary key on a generated column, an `ENUM` and a `SET`, an unsigned number and `ON UPDATE CURRENT_TIMESTAMP` on a column, a character set on a table or a column, a comment on a table or a column, an index inside `CREATE TABLE`, `LOCK` and `ALGORITHM` on an `ALTER TABLE`, and every `ALTER TABLE` but one added, dropped or renamed column or a renamed table, which `toStatements()` gives an index after its table and each operation a statement of its own |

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

A dialect renders for one version of its engine, given to its constructor, and refuses what that
version does not run:

```php
$update = Update::create()->table('users')->set('name', 'x')->returning('id');

$update->toSql(new MariaDbDialect('13.0')); // UPDATE `users` SET `name` = 'x' RETURNING `id`
$update->toSql(new MariaDbDialect('11.8')); // UnsupportedFeatureException: MariaDB supports RETURNING on UPDATE from 13.0, and this dialect renders for 11.8.
```

The version keeps its leading digits and dots and drops the rest, so a server's own report of its
version is taken as it is, and one that does not start with a digit is refused:

```php
new MariaDbDialect('11.8.9-MariaDB-ubu2404')->version; // 11.8.9
new MariaDbDialect('latest');                          // InvalidArgumentException: A dialect's version starts with its digits, such as 11.8; got 'latest'.
```

**A dialect with no version renders for none in particular.** It refuses every feature its engine
gained in a version the dialect records, `RETURNING` on MariaDB and `MERGE` on PostgreSQL among them,
so that nothing it renders fails on an older server. `MariaDb105Dialect` and `Postgres15Dialect` are
presets, the parent dialect at 10.5 and at 15 or at the later version they are given, and refuse an
earlier one. `versionAtLeast()` compares the version a dialect renders for, and takes a number that
a version leaves out as zero:

```php
new MariaDbDialect('11.8')->versionAtLeast('10.6'); // true
new MariaDbDialect('13')->versionAtLeast('13.0');   // true
new MariaDbDialect()->versionAtLeast('10.6');       // false — no version is at least any
new MariaDb105Dialect()->version;                   // 10.5
```

**`Dialect::fromPdo()` gives the dialect for the server a connection is open to, at that server's
version**, which is the dialect to prepare the connection's statements for:

```php
$pdo = new PDO('sqlite::memory:');

Dialect::fromPdo($pdo);          // SqliteDialect
Dialect::fromPdo($pdo)->version; // 3... — the SQLite library PHP was built with
```

PDO's `mysql` driver connects to MariaDB and to MySQL alike. MariaDB names itself in its version and
gets the MariaDB dialect for that version, `MariaDb105Dialect` from 10.5 on. MySQL gets
`MariaDbDialect` with no version, as a MySQL version says nothing about MariaDB's features; there is
no MySQL dialect here, and nothing in this library is measured against MySQL. PostgreSQL gets
`Postgres15Dialect` from 15 on, and a driver other than those three gets `DefaultDialect`.

[↑ Back to top](#)

## Selecting a dialect by DSN

`Dialect::fromDsn()` mirrors how PDO DSNs identify drivers:

```php
Dialect::fromDsn('mariadb://localhost/app');                  // MariaDbDialect
Dialect::fromDsn('mariadb://localhost/app?version=11.8');     // MariaDb105Dialect
Dialect::fromDsn('mysql://localhost/app');                    // MariaDbDialect
Dialect::fromDsn('postgres://localhost/app');                 // PostgresDialect
Dialect::fromDsn('pgsql://localhost/app');                    // PostgresDialect
Dialect::fromDsn('postgresql://localhost/app?version=15');    // Postgres15Dialect
Dialect::fromDsn('sqlite::memory:');                          // SqliteDialect
Dialect::fromDsn('sqlite:/var/lib/app.db');                   // SqliteDialect
Dialect::fromDsn('sqlsrv:Server=localhost;Database=app');     // DefaultDialect — an unknown scheme
```

The `version` parameter becomes the dialect's version, and from the version a preset names, the
preset carries it:

```php
Dialect::fromDsn('mariadb://localhost/app?version=11.8')->version;  // 11.8
Dialect::fromDsn('mariadb://localhost/app?version=10.4');           // MariaDbDialect
Dialect::fromDsn('postgresql://localhost/app?version=14')->version; // 14
```

- `mariadb`/`mysql` `?version=10.5` or later → `MariaDb105Dialect`, earlier → `MariaDbDialect`
- `postgres`/`pgsql`/`postgresql` `?version=15` or later → `Postgres15Dialect`, earlier → `PostgresDialect`

A version that does not start with a digit counts as none. `sqlite` and `sqlite3` give
`SqliteDialect` whatever follows them, the version included, which it gates nothing on. A PDO DSN
carries no version, so a dialect resolved from one has none; `Dialect::fromPdo()` asks the server.

An unknown scheme falls back to `DefaultDialect` rather than throwing.

[↑ Back to top](#)

## Vendor-specific feature gates

When a builder asks a dialect to render a feature it does not support, the dialect throws `Rak200\SqlBuilder\Dialect\UnsupportedFeatureException` at render time. The gate fires the moment you call `__toString()` / `toSql()` / `prepare()` — not when you call the builder method.

**`supports()` answers before anything renders**, for each `Rak200\SqlBuilder\Dialect\Feature`, at
the dialect's version, and `supportedSince()` gives the version that brings a feature:

```php
$dialect = new MariaDbDialect('11.8');

$dialect->supports(Feature::DeleteAlias);           // true
$dialect->supports(Feature::UpdateReturning);       // false
$dialect->supportedSince(Feature::UpdateReturning); // 13.0
$dialect->supportedSince(Feature::LateralJoin);     // false — in no version
```

A `Feature` is a capability that some dialect refuses. The table gives each dialect's answer, with
the version where one brought the feature; a row with no `Feature` is one every dialect renders,
and says how each writes it. A `Feature` that every dialect has come to render stays, deprecated,
until a breaking release removes it, and every dialect supports it: `UpdateFrom` and `DeleteUsing`,
since MariaDB writes them as its multi-table UPDATE and DELETE and SQLite writes `DeleteUsing` as
`WHERE EXISTS`. What a dialect still refuses beside them has a `Feature` of its own.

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
| `RETURNING` on INSERT — `Feature::InsertReturning` | ✅ | ✅ | ✅ *(from 10.5)* | ✅ |
| `RETURNING` on UPDATE — `Feature::UpdateReturning` | ✅ | ✅ | ✅ *(from 13.0)* | ✅ |
| `RETURNING` on DELETE — `Feature::DeleteReturning` | ✅ | ✅ | ✅ *(from 10.0.5)* | ✅ |
| An alias on a DELETE of one table — `Feature::DeleteAlias` | ✅ | ✅ | ✅ *(from 11.6)* | ✅ |
| `UPDATE ... FROM` (multi-table) — `Feature::UpdateFrom`, deprecated | ✅ | ✅ | ✅ *(as a multi-table UPDATE)* | ✅ |
| `DELETE ... USING` (multi-table) — `Feature::DeleteUsing`, deprecated | ✅ | ✅ | ✅ *(as a multi-table DELETE)* | ✅ *(as `WHERE EXISTS`)* |
| `ORDER BY` / `LIMIT` on UPDATE — `Feature::UpdateOrderByLimit` | ✅ | ❌ | ✅ | ❌ |
| `ORDER BY` / `LIMIT` on DELETE — `Feature::DeleteOrderByLimit` | ✅ | ❌ | ✅ | ❌ |
| `ORDER BY` on a multi-table UPDATE — `Feature::UpdateFromOrderBy` | ✅ | ❌ | ❌ *(runs, with values from the wrong rows)* | ❌ |
| `RETURNING` on a multi-table UPDATE — `Feature::UpdateFromReturning` | ✅ | ✅ | ❌ | ✅ |
| `ORDER BY` / `LIMIT` on a multi-table DELETE — `Feature::DeleteUsingOrderByLimit` | ✅ | ❌ | ✅ *(from 11.8)* | ❌ |
| `RETURNING` on a multi-table DELETE — `Feature::DeleteUsingReturning` | ✅ | ✅ | ❌ | ✅ |
| `MERGE` (SQL:2003) — `Feature::Merge` | ✅ | ✅ *(from 15)* | ❌ | ❌ |
| `RETURNING` on MERGE — `Feature::MergeReturning` | ✅ | ✅ *(from 17)* | ❌ | ❌ |
| `LATERAL` joins — `Feature::LateralJoin` | ✅ | ✅ | ❌ | ❌ |
| `FULL JOIN` — `Feature::FullJoin` | ✅ | ✅ | ❌ | ✅ |
| `ROLLUP` — `Feature::Rollup` | ✅ | ✅ | ✅ *(as `WITH ROLLUP`)* | ❌ |
| `CUBE` — `Feature::Cube` | ✅ | ✅ | ❌ | ❌ |
| `GROUPING SETS` — `Feature::GroupingSets` | ✅ | ✅ | ❌ | ❌ |
| A `GROUPS` frame, `Window::groups()` — `Feature::GroupsFrame` | ✅ | ✅ | ❌ | ✅ |
| A row lock, `FOR UPDATE` or `FOR SHARE`, waiting or `NOWAIT` — `Feature::RowLocking` | ✅ | ✅ | ✅ *(`FOR SHARE` as `LOCK IN SHARE MODE`)* | ❌ |
| `SKIP LOCKED` on a lock — `Feature::LockSkipLocked` | ✅ | ✅ | ✅ *(from 10.6)* | ❌ |
| A lock on the tables named, `OF` — `Feature::LockOf` | ✅ | ✅ | ❌ | ❌ |
| A lock beside `GROUP BY`, `HAVING` or `DISTINCT` — `Feature::LockWithGrouping` | ✅ | ❌ | ✅ | ❌ |
| A locked operand of `UNION`, `INTERSECT` or `EXCEPT` — `Feature::LockInSetOperation` | ✅ | ❌ | ✅ | ❌ |
| `EXCEPT ALL` — `Feature::ExceptAll` | ✅ | ✅ | ✅ *(from 10.5)* | ❌ |
| `INTERSECT ALL` — `Feature::IntersectAll` | ✅ | ✅ | ✅ *(from 10.5)* | ❌ |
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
| A descending index key — `Feature::DescendingIndex` | ✅ | ✅ | ✅ *(from 10.8)* | ✅ |
| `NULLS FIRST` / `NULLS LAST` on an index key — `Feature::IndexNullsPlacement` | ✅ | ✅ | ❌ | ❌ |
| A partial index, `Index::where()` — `Feature::PartialIndex` | ✅ | ✅ | ❌ | ✅ |
| `INCLUDE` on an index — `Feature::IndexInclude` | ✅ | ✅ | ❌ | ❌ |
| A method other than a B-tree, `Index::using()` — `Feature::NonBTreeIndex` | ✅ | ✅ | ❌ | ❌ |
| `Index::concurrently()` — `Feature::ConcurrentIndex` | ✅ *(`CONCURRENTLY`)* | ✅ *(`CONCURRENTLY`)* | ✅ *(as `LOCK=NONE`)* | ❌ |
| `autoIncrement()` | ✅ | ✅ *(as an identity column)* | ✅ | ✅ *(on the whole primary key)* |
| `modifyColumn()` — `Feature::ModifyColumn` | ✅ | ✅ *(as `ALTER COLUMN`)* | ✅ | ❌ |
| A stored generated column, `Column::generatedAs(…, stored: true)` | ✅ | ✅ | ✅ | ✅ |
| A virtual generated column, `Column::generatedAs()` — `Feature::VirtualGeneratedColumn` | ✅ | ✅ *(from 18)* | ✅ | ✅ |
| A generated column's expression changed by `modifyColumn()` — `Feature::ModifyGeneratedColumn` | ✅ | ✅ *(from 17)*, as `SET EXPRESSION` | ✅ | ❌ |
| `renameColumn()` — `Feature::RenameColumn` | ✅ | ✅ | ✅ *(from 10.5)* | ✅ |
| A rename beside another `ALTER TABLE` operation — `Feature::RenameWithOtherChanges` | ✅ | ❌ | ✅ *(from 10.5)*, a column's, except beside a change to that column; `toStatements()` gives such a change, and a table's rename, an ALTER TABLE of its own | ❌ |
| A foreign key dropped and added again by its name in one `ALTER TABLE` — `Feature::RedefineForeignKey` | ✅ | ✅ | ✅ *(from 12.1)* | ❌ |
| A constraint added without checking the rows, `notValid()`, and checked later, `validateConstraint()` — `Feature::NotValidConstraint` | ✅ | ✅ *(checked in an `ALTER TABLE` of its own, through `toStatements()`)* | ❌ | ❌ |
| How much an `ALTER TABLE` may lock its table and work on it, `lock()` and `algorithm()` — `Feature::AlterLockAlgorithm` | ✅ | ❌ | ✅ | ❌ |
| An `ENUM` or a `SET`, `Column::values()` — `Feature::EnumColumn` | ✅ | ❌ | ✅ | ❌ |
| An unsigned number, `Column::unsigned()` — `Feature::UnsignedColumn` | ✅ | ❌ | ✅ | ❌ |
| A column's character set, `Column::charset()` — `Feature::ColumnCharset` | ✅ | ❌ | ✅ | ❌ |
| A table's default character set and collation, `Table::charset()` — `Feature::TableCharset` | ✅ | ❌ | ✅ | ❌ |
| A column's collation, `Column::collation()` | ✅ | ✅ *(changed with its type)* | ✅ | ✅ |
| `ON UPDATE CURRENT_TIMESTAMP`, `Column::onUpdateCurrentTimestamp()` — `Feature::OnUpdateCurrentTimestamp` | ✅ | ❌ | ✅ | ❌ |
| A comment on a table or a column, `comment()` — `Feature::Comments` | ✅ | ✅ *(as `COMMENT ON`, through `toStatements()`)* | ✅ *(up to 1024 characters on a column and 2048 on a table, none beyond U+FFFF)* | ❌ |
| A comment inside `CREATE TABLE`, `ALTER TABLE` or a column definition — `Feature::CommentInTable` | ✅ | ❌ | ✅ | ❌ |
| `SET DEFAULT` on a foreign key — `Feature::ForeignKeySetDefault` | ✅ | ✅ | ❌ | ✅ |
| `NULLS [NOT] DISTINCT` on UNIQUE — `Feature::NullsDistinct` | ✅ | ✅ *(from 15)* | ❌ | ❌ |
| `CREATE VIEW IF NOT EXISTS` — `Feature::ViewIfNotExists` | ✅ | ❌ | ✅ | ✅ |
| `CREATE TEMPORARY VIEW` — `Feature::TemporaryView` | ✅ | ✅ | ❌ | ✅ |
| `SCHEMA` DDL (CREATE/DROP/ALTER) — `Feature::Schemas` | ✅ | ✅ | ❌ *(a prefix, or a database)* | ❌ *(an attached database)* |
| `Sequence::nextVal()` — `Feature::Sequences` | ✅ *(`NEXT VALUE FOR`)* | ✅ *(`nextval()`)* | ✅ *(`NEXT VALUE FOR`)* | ❌ |
| `Sequence::noCache()` — `Feature::Sequences` | ✅ *(`NO CACHE`)* | ✅ *(`CACHE 1`)* | ✅ *(`NOCACHE`)* | ❌ |
| `Sequence::noCycle()` — `Feature::Sequences` | ✅ *(`NO CYCLE`)* | ✅ *(`NO CYCLE`)* | ✅ *(`NOCYCLE`)* | ❌ |
| `CASCADE` / `RESTRICT` on `DROP SEQUENCE` — `Feature::DropSequenceCascade` | ✅ | ✅ | ❌ | ❌ |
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

**Each version is the first release measured to run the feature**, from MariaDB 10.4, 10.5, 10.6,
10.11, 11.4, 11.5, 11.6, 11.7, 11.8, 12.3, 13.0 and 13.1 and PostgreSQL 14, 15, 16, 17 and 18, except
`RETURNING` on DELETE: MariaDB documents it from 10.0.5, and 10.4, the oldest measured, runs it.
**A descending index key is refused before 10.8 rather than built ascending**, which is what
MariaDB 10.4 to 10.7 do with `DESC` on a key: they take it, and `SHOW INDEX` reads the key as `A`.
That boundary was measured on 10.7 and 10.8 as well as the rest.
**An alias on DELETE is refused before 11.6 rather than rewritten.** MariaDB's multi-table form,
``DELETE `u` FROM `users` AS `u` ``, runs on every version measured, but through 10.11 it fails
with error 1093 once a subquery reads the same table, which is the one statement that needs the
alias; without one, a column is qualified with the table's own name.
**A foreign key dropped and added again by its name is split before 12.1 rather than refused.**
Until the `ALTER TABLE` ends, MariaDB before 12.1 keeps the name of a foreign key the statement
drops, and refuses to add one by it with error 121
([MDEV-30416](https://jira.mariadb.org/browse/MDEV-30416), open). 12.1 names foreign keys per table
rather than per database ([MDEV-28933](https://jira.mariadb.org/browse/MDEV-28933)), and takes the
drop and the add in one statement. Before it, `toStatements()` gives the add an `ALTER TABLE` of its
own, and `toSql()` refuses it. That boundary was measured on 10.4, 10.5, 10.6, 10.11, 11.0, 11.4,
11.8, 12.0, 12.1 and 13.1, where a `CHECK` or an index dropped and added again by its name runs in
one statement on every version. **No version takes a `CHECK` by the name of a foreign key beside that
key's drop**: 10.4 to 13.1 answer with error 1826, so the dialect splits that on every version.
**A name alone does not say what `dropConstraint()` drops, so the dialect takes it for one of the kind
added.** A foreign key added after it is split on every version, as a name alone is dropped with
`DROP CONSTRAINT`, and 12.1 and later take the two together only after `DROP FOREIGN KEY`. A `CHECK`
added after it is not split: a `CHECK` changed by its name runs in one statement, which leaves the
table the one it had where a row breaks the new one. Where the name was a foreign key's, MariaDB
refuses that statement, so give `dropConstraint()` the key itself.
**No version takes a change to a column, or its drop, beside its rename**: 10.5 to 13.1 report the
column unknown by either name and in either order, so the dialect splits that on every version.
**A table's rename is split on every version too, though each runs it beside another operation**:
where that statement copies the table, 10.4 to 13.1 drop the table's foreign keys without a word
([MDEV-25885](https://jira.mariadb.org/browse/MDEV-25885), open), and which statement copies it
depends on the table. So `toSql()` refuses a table's rename beside any other operation, and
`toStatements()` runs it last, alone ([DDL](ddl.md#alter-table)). The pipeline
runs every version gate against the servers of its database job, MariaDB 11.8 and PostgreSQL 17,
rendered by the dialect `fromPdo()` gives each, and the test suite renders a statement for each
`Feature` on every dialect, so that the table, the dialects' answers and the renderers cannot
disagree.

**MariaDB's `WITH ROLLUP` covers the whole `GROUP BY`**, so a `ROLLUP` renders that way only when it is the entire clause and its items are plain expressions, and never beside `ORDER BY`, which MariaDB refuses (*Incorrect usage of CUBE/ROLLUP and ORDER BY*). **`NULLS FIRST` and `NULLS LAST` are emulated** by sorting on `expr IS NULL` first, `DESC` or `ASC`, so under `prepare()` a value in the expression binds twice. **A `FULL JOIN` is refused rather than rendered**: MariaDB has no full outer join and reads `FULL` as an alias for the table before it, so `a FULL JOIN b USING (id)` runs as an inner join and returns its rows without an error ([MDEV-13648](https://jira.mariadb.org/browse/MDEV-13648) tracks the join). **`SET DEFAULT` on a foreign key is refused for the same reason**: MariaDB creates the constraint with no error and no warning, and records `RESTRICT`. The rest of the MariaDB column was measured by executing each feature against MariaDB 11.8 and 13.1. **The PostgreSQL dialects refuse what PostgreSQL 17 rejects**: `DO UPDATE` without a conflict target, `IF NOT EXISTS` on a view, where `orReplace()` is its form, a rename that is not the one operation of its `ALTER TABLE`, and `ORDER BY` or `LIMIT` on UPDATE and DELETE. A targetless `DO NOTHING` stays, as PostgreSQL accepts it.

**Row locks were measured on MariaDB 10.4, 10.5, 10.6, 11.8 and 13.1 and PostgreSQL 17.** MariaDB
parses `FOR SHARE` in none of them and `LOCK IN SHARE MODE` in all, rejects `SKIP LOCKED` before
10.6 and `OF` in every one, and takes a lock only after `LIMIT`, which is where every dialect writes
it. PostgreSQL rejects a lock on a query with `GROUP BY`, `HAVING` or `DISTINCT`, and on an operand of
a set operation, which its dialect refuses; beside an aggregate or a window function, on the nullable
side of an outer join, and over a derived table that groups or is a set operation, it reports the
error itself. `NOWAIT` runs on every engine that locks rows, so it has no `Feature` of its own.

**`EXCEPT ALL` and `INTERSECT ALL` were measured on the same servers and on SQLite 3.40, 3.46 and
3.54**, with rows repeated on both sides. MariaDB rejects both on 10.4 and runs both from 10.5;
SQLite rejects both. MariaDB and PostgreSQL give `INTERSECT ALL` precedence over `UNION` and
`EXCEPT` as they give it `INTERSECT`, so every dialect but SQLite's puts the running result in
parentheses before either.

**`DISTINCT ON` was measured on PostgreSQL 17, MariaDB 10.4 and 13.1 and SQLite 3.40 and 3.54.**
MariaDB and SQLite reject it as a syntax error, and run the `ROW_NUMBER()` form their refusal names
with the same rows. PostgreSQL rejects `DISTINCT` beside it, in either order, and a lock beside it,
which its dialect refuses, and an ORDER BY that does not start with its expressions, which it
reports itself, as it matches a qualified column with an unqualified one and a position with the
column at it.

**A `GROUPS` frame was measured on MariaDB 10.4, 12.3 and 13.1, PostgreSQL 18 and SQLite 3.40 and
3.46.** MariaDB rejects it as a syntax error, and runs the `DENSE_RANK()` form its refusal names, which
gives the sums PostgreSQL gives both ([Expressions](expressions.md#window-functions-over)).

**The portable functions were measured on MariaDB 10.4 and 13.1, PostgreSQL 17 and SQLite 3.40,
3.46 and 3.54**, and the test suite runs each of them on every engine. MariaDB reads `||` as a
logical OR, and rejects `BIGINT`, `DOUBLE PRECISION`, `TEXT` and `TIMESTAMP` in a `CAST`, a bound
`SEPARATOR` and `FILTER` as syntax errors. PostgreSQL rejects `||` between two operands neither of
which is text, `STRING_AGG()` of an integer, and an `EXTRACT()` or a date sum on text it cannot
type. SQLite has no `EXTRACT`, reads a `CAST` to `DATE` as a number, carries a month that runs past
its end into the next, and gives an integer from `RANDOM()`. What each engine makes of the values
it is given is in [Expressions](expressions.md#portable-functions).

**The multi-table writes were measured on MariaDB 10.4 to 13.1, PostgreSQL 17 and SQLite 3.40, 3.46
and 3.54.** MariaDB runs its multi-table UPDATE and DELETE on every version, an alias included, and
takes `LIMIT` on the UPDATE throughout, counting rows of the join; 11.7 rejects `ORDER BY` and `LIMIT`
on the DELETE and 11.8 runs both, and no version takes `RETURNING` on either, 13.1 included. MariaDB
also runs a sorted multi-table UPDATE on every version, and whether the rows come out right depends
on the plan it picks: sorted on a column of the other table, the UPDATE set each row from the last row
the join read on 10.4, 10.5, 10.6, 10.11, 11.0, 11.4, 11.8 and 13.1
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
| `Expr::uuid('aaaa-…')` | `'aaaa-…'` (Postgres adds `::uuid` cast on literals/parameters) | `UNHEX(REPLACE('aaaa-…', '-', ''))` | `'aaaa-…'` |
| `Expr::uuid(Expr::ref('id'))` | `` `id` `` (no cast on column refs) | ``UNHEX(REPLACE(`id`, '-', ''))`` | `` `id` `` |
| `Expr::uuidColumn('id')` | `` `id` `` | `` LOWER(INSERT(… HEX(`id`) …)) AS `id` `` (the alias, or the column's own name, after the call) | `` `id` `` |

SQLite keeps a UUID as the text it was given. Its column is `TEXT` rather than `UUID` because SQLite reads a type it does not know as numeric, and would store a UUID of 32 decimal digits as a float.

Postgres adds the `::uuid` cast only when it's needed (literal / parameter contexts where Postgres can't infer the type). For example:

```php
Insert::create()->into('users')->columns('id')->values(Expr::uuid('aaaa-bbbb'));
// PostgreSQL: INSERT INTO "users" ("id") VALUES ('aaaa-bbbb'::uuid)
// MariaDB:    INSERT INTO `users` (`id`) VALUES (UNHEX(REPLACE('aaaa-bbbb', '-', '')))
```

On MariaDB the conversion uses functions every MariaDB and MySQL has. MariaDB has no `UUID_TO_BIN()` or `BIN_TO_UUID()`, which are MySQL's ([MDEV-15854](https://jira.mariadb.org/browse/MDEV-15854)). The bytes are the ones `UUID_TO_BIN()` writes without its swap flag, so a column that either one filled reads back the same. Reading back, `HEX()` gives the 32 digits and `INSERT()` restores the hyphens, in lower case:

```sql
LOWER(INSERT(INSERT(INSERT(INSERT(HEX(`id`), 9, 0, '-'), 14, 0, '-'), 19, 0, '-'), 24, 0, '-')) AS `id`
```

A projected UUID column keeps a name on MariaDB, as it does unwrapped on the other dialects: the wrapper's alias, else the column's alias, else the last part of the column's name. The input is not validated: a string that is not hexadecimal once its hyphens are removed becomes NULL, where `UUID_TO_BIN()` would raise an error.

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

$insert->toSql(new MariaDbDialect('11.8'));
// INSERT INTO `app_history_migrations` (`version`) VALUES ('1')

$history = new MariaDbDialect('11.8', SchemaNames::Database);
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

1. Create `src/Dialect/<Vendor>/<Vendor>Dialect.php` extending `DefaultDialect` (or another existing dialect). Override `supportedSince()` with the dialect's answer for each `Feature` it refuses, `false`, or gains in a version, that version.
2. If the vendor uses different identifier quoting or string escaping, override `quoteIdentifier()`, `quoteSingleIdentifier()` and `quoteValue()` on the dialect itself, the first two through `quoteParts()` and `quotePart()`, which take the quote character and read an [escaped dot](names.md); `columnType()` if it names column types differently, and `dateTimeLiteral()` if it writes a date and time differently, as `PostgresDialect` does.
3. For each component whose rendering deviates, create a renderer in `src/Dialect/<Vendor>/Renderer/` extending the matching default renderer, then override the protected `xxxRenderer()` accessor on the dialect to wire it in. A renderer that gates on a version asks `$this->dialect->supports()`, and refuses with `UnsupportedFeatureException::forVersion()`, whose message names the version that brings the feature and the dialect's own.
4. Add unit tests under `tests/Unit/Dialect/` — both vendor-specific assertions and a dialect-propagation case to make sure nested expressions inherit the dialect — and the dialect to `FeatureTest`, which fails where its answers and its renderers disagree.
5. Register the scheme in `DsnParser::resolve()` for `Dialect::fromDsn()`, and the PDO driver's name in `Dialect::fromPdo()`.

[Renderers](renderers.md) has the composition model: every renderer, the accessor that wires it in, and what each engine overrides.

[↑ Back to top](#)

## Default dialect singleton

`Dialect::default()` returns a process-wide singleton — the same instance every time. `__toString()` on every builder uses it. To avoid mutating the singleton when running prepared statements, call `withBinder()` (which clones the dialect and resets renderer caches on the clone). End users typically don't call this directly — `prepare()` does.

[↑ Back to top](#)
