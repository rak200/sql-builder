[← Docs index](README.md)

# Dialects

```php
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
```

A **dialect** owns how every builder turns into SQL. Builders are thin data carriers; calling `__toString()` is just `Dialect::default()->renderXxx($this)`. To target a specific vendor or version, pass a dialect to `toSql()`:

```php
$query = Select::create()->from('users');

(string) $query;                                // SELECT * FROM `users` — the default dialect
$query->toSql(new PostgresDialect());           // SELECT * FROM "users"
$query->toSql(Dialect::fromDsn('pgsql://h/db')); // SELECT * FROM "users"
```

## Contents

- [Available dialects](#available-dialects)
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
| `PostgresDialect` | double quotes (`"`) | Postgres < 15; rejects `ON DUPLICATE KEY UPDATE`, `NULLS NOT DISTINCT`, `MERGE`, a targetless `ON CONFLICT DO UPDATE`, `CREATE VIEW IF NOT EXISTS`, a rename beside another `ALTER TABLE` operation, and `ORDER BY` / `LIMIT` on UPDATE and DELETE; renders DDL with PostgreSQL's type names, identity columns and `ALTER COLUMN`; writes a date and time with its UTC offset, inline and bound |
| `Postgres15Dialect` | double quotes (`"`) | Postgres 15+; re-enables `NULLS [NOT] DISTINCT` and `MERGE` |
| `MariaDbDialect` | backticks (`` ` ``) | MariaDB / MySQL base; rejects `UPDATE ... FROM`, `DELETE ... USING`, `RETURNING`, `NULLS [NOT] DISTINCT`, `MERGE`, `LATERAL`, `FULL JOIN`, `CUBE`, `GROUPING SETS`, temporary views, and `SET DEFAULT` on a foreign key; renders a `GROUP BY` that is one `ROLLUP` as `WITH ROLLUP`; emulates `NULLS FIRST` / `NULLS LAST`; translates `Insert::onConflict()` → `ON DUPLICATE KEY UPDATE`, `doNothing()` included, `Expr::excluded()` → `VALUES()` and `defaultValues()` → `() VALUES ()`; rejects a constraint as the conflict target; rewrites null-safe operators to `<=>`; reads a set operand with a `WITH` of its own from a derived table; simulates schemas via name-prefix flattening |
| `MariaDb105Dialect` | backticks (`` ` ``) | MariaDB 10.5+; re-enables `RETURNING` on INSERT and DELETE, and keeps refusing it on UPDATE, which MariaDB rejects through 11.8; otherwise inherits MariaDB behaviour |
| `SqliteDialect` | backticks (`` ` ``) | SQLite 3.39+; doubles only the single quote and writes a boolean as `1` / `0`; renders set operands bare, null-safe operators as `IS` / `IS NOT`, and DDL in SQLite's forms: `INTEGER PRIMARY KEY AUTOINCREMENT`, `NOT NULL` on a primary key, a non-literal `DEFAULT` in parentheses, TRUNCATE as `DELETE FROM`; rejects `ON DUPLICATE KEY UPDATE`, a constraint as the conflict target, an upsert after `DEFAULT VALUES`, `DELETE ... USING`, `ORDER BY` / `LIMIT` on UPDATE and DELETE, `MERGE`, `LATERAL`, `ROLLUP`, `CUBE`, `GROUPING SETS`, `ANY` / `SOME` / `ALL`, sequences, schema DDL, an index inside `CREATE TABLE`, and every `ALTER TABLE` but one added, dropped or renamed column or a renamed table |

Every dialect quotes each part of a qualified name on its own and doubles its quote character inside
a part, so ``quoteIdentifier('a`b')`` is ``` `a``b` ``` and `quoteIdentifier('t.*')` is `` `t`.* ``. A name
that arrives already quoted is quoted again rather than passed through. `quoteSingleIdentifier()`
quotes one identifier whole instead, dots included, for a name that is never qualified, as an index's
is: `quoteSingleIdentifier('rep.ix')` is `` `rep.ix` ``.

**`SqliteDialect` keeps the backticks**, although SQLite reads the standard double quotes too: it
takes a double-quoted name that matches no column for a string, so a misspelled column would
compare as a constant instead of failing. **It reads no version.** It renders for SQLite 3.39 and
later, where `RIGHT` and `FULL` joins arrived, and an older SQLite rejects what it lacks with an
error of its own: those joins before 3.39, `RETURNING` before 3.35, `UPDATE ... FROM` before 3.33.

[↑ Back to top](#)

## Selecting a dialect by DSN

`Dialect::fromDsn()` mirrors how PDO DSNs identify drivers:

```php
Dialect::fromDsn('mariadb://localhost/app');                  // MariaDbDialect
Dialect::fromDsn('mariadb://localhost/app?version=10.5');     // MariaDb105Dialect
Dialect::fromDsn('mysql://localhost/app');                    // MariaDbDialect
Dialect::fromDsn('postgres://localhost/app');                 // PostgresDialect
Dialect::fromDsn('pgsql://localhost/app');                    // PostgresDialect
Dialect::fromDsn('postgresql://localhost/app?version=15');    // Postgres15Dialect
Dialect::fromDsn('sqlite::memory:');                          // SqliteDialect
Dialect::fromDsn('sqlite:/var/lib/app.db');                   // SqliteDialect
Dialect::fromDsn('sqlsrv:Server=localhost;Database=app');     // DefaultDialect — an unknown scheme
```

Recognised version hints:
- `mariadb`/`mysql` `?version=10.5` (or ≥ 10.5) → `MariaDb105Dialect`
- `postgres`/`pgsql`/`postgresql` `?version=15` (or ≥ 15) → `Postgres15Dialect`

`sqlite` and `sqlite3` give `SqliteDialect` whatever follows them, a version included.

Older versions or unknown schemes fall back to the closest base dialect rather than throwing.

[↑ Back to top](#)

## Vendor-specific feature gates

When a builder asks a dialect to render a feature it does not support, the dialect throws `Rak200\SqlBuilder\Dialect\UnsupportedFeatureException` at render time. The gate fires the moment you call `__toString()` / `toSql()` / `prepare()` — not when you call the builder method.

Selected gates:

| Feature | Default | Postgres < 15 | Postgres 15+ | MariaDB | MariaDB 10.5+ | SQLite |
|---------|:-------:|:-------------:|:------------:|:-------:|:-------------:|:------:|
| `INSERT ... ON DUPLICATE KEY UPDATE` | ✅ | ❌ | ❌ | ✅ | ✅ | ❌ |
| `INSERT ... ON CONFLICT (...) DO UPDATE` | ✅ | ✅ | ✅ | ✅ *(translated)* | ✅ *(translated)* | ✅ |
| `INSERT ... ON CONFLICT (...) DO NOTHING` | ✅ | ✅ | ✅ | ✅ *(translated)* | ✅ *(translated)* | ✅ |
| `ON CONFLICT ON CONSTRAINT` (`onConflictConstraint()`) | ✅ | ✅ | ✅ | ❌ | ❌ | ❌ |
| `Expr::excluded()` | ✅ *(as `EXCLUDED.col`)* | ✅ *(as `EXCLUDED.col`)* | ✅ *(as `EXCLUDED.col`)* | ✅ *(as `VALUES(col)`)* | ✅ *(as `VALUES(col)`)* | ✅ *(as `EXCLUDED.col`)* |
| `DEFAULT VALUES` (`defaultValues()`) | ✅ | ✅ | ✅ | ✅ *(as `() VALUES ()`)* | ✅ *(as `() VALUES ()`)* | ✅ *(without an upsert)* |
| `onConflictWhere()` | ✅ | ✅ | ✅ | ❌ | ❌ | ✅ |
| `ON CONFLICT DO UPDATE` without a target | ✅ | ❌ | ❌ | ✅ *(translated)* | ✅ *(translated)* | ✅ |
| `RETURNING` on INSERT / DELETE | ✅ | ✅ | ✅ | ❌ | ✅ | ✅ |
| `RETURNING` on UPDATE | ✅ | ✅ | ✅ | ❌ | ❌ | ✅ |
| Index inside `CREATE TABLE` / `ALTER TABLE` | ✅ | ❌ | ❌ | ✅ | ✅ | ❌ |
| `autoIncrement()` | ✅ | ✅ *(as an identity column)* | ✅ *(as an identity column)* | ✅ | ✅ | ✅ *(on the whole primary key)* |
| `modifyColumn()` | ✅ | ✅ *(as `ALTER COLUMN`)* | ✅ *(as `ALTER COLUMN`)* | ✅ | ✅ | ❌ |
| A rename beside another `ALTER TABLE` operation | ✅ | ❌ | ❌ | ✅ | ✅ | ❌ |
| `SET DEFAULT` on a foreign key | ✅ | ✅ | ✅ | ❌ | ❌ | ✅ |
| `UPDATE ... FROM` (multi-table) | ✅ | ✅ | ✅ | ❌ | ❌ | ✅ |
| `DELETE ... USING` (multi-table) | ✅ | ✅ | ✅ | ❌ | ❌ | ❌ |
| `ORDER BY` / `LIMIT` on UPDATE and DELETE | ✅ | ❌ | ❌ | ✅ | ✅ | ❌ |
| `CREATE VIEW IF NOT EXISTS` | ✅ | ❌ | ❌ | ✅ | ✅ | ✅ |
| `CREATE TEMPORARY VIEW` | ✅ | ✅ | ✅ | ❌ | ❌ | ✅ |
| `MERGE` (SQL:2003) | ✅ | ❌ | ✅ | ❌ | ❌ | ❌ |
| `NULLS [NOT] DISTINCT` on UNIQUE | ✅ | ❌ | ✅ | ❌ | ❌ | ❌ |
| `SCHEMA` DDL (CREATE/DROP/ALTER) | ✅ | ✅ | ✅ | ❌ *(table-prefix sim)* | ❌ | ❌ *(an attached database)* |
| `Sequence::nextVal()` | ✅ *(`NEXT VALUE FOR`)* | ✅ *(`nextval()`)* | ✅ *(`nextval()`)* | ✅ *(`NEXT VALUE FOR`)* | ✅ *(`NEXT VALUE FOR`)* | ❌ |
| `Sequence::noCache()` | ✅ *(`NO CACHE`)* | ✅ *(`CACHE 1`)* | ✅ *(`CACHE 1`)* | ✅ *(`NOCACHE`)* | ✅ *(`NOCACHE`)* | ❌ |
| `Sequence::noCycle()` | ✅ *(`NO CYCLE`)* | ✅ *(`NO CYCLE`)* | ✅ *(`NO CYCLE`)* | ✅ *(`NOCYCLE`)* | ✅ *(`NOCYCLE`)* | ❌ |
| `CASCADE` / `RESTRICT` on `DROP SEQUENCE` | ✅ | ✅ | ✅ | ❌ | ❌ | ❌ |
| `LATERAL` joins | ✅ | ✅ | ✅ | ❌ | ❌ | ❌ |
| `FULL JOIN` | ✅ | ✅ | ✅ | ❌ | ❌ | ✅ |
| `ROLLUP` | ✅ | ✅ | ✅ | ✅ *(as `WITH ROLLUP`)* | ✅ *(as `WITH ROLLUP`)* | ❌ |
| `CUBE` / `GROUPING SETS` | ✅ | ✅ | ✅ | ❌ | ❌ | ❌ |
| `NULLS FIRST` / `NULLS LAST` in `ORDER BY` | ✅ | ✅ | ✅ | ✅ *(emulated)* | ✅ *(emulated)* | ✅ |
| `OFFSET` without `LIMIT` | ✅ *(after `LIMIT -1`)* | ✅ | ✅ | ✅ *(after the largest `LIMIT`)* | ✅ *(after the largest `LIMIT`)* | ✅ *(after `LIMIT -1`)* |
| `Binary::Regexp` | ✅ *(as `REGEXP`)* | ✅ *(as `~`)* | ✅ *(as `~`)* | ✅ *(as `REGEXP`)* | ✅ *(as `REGEXP`)* | ✅ *(as `REGEXP`)* |

**MariaDB's `WITH ROLLUP` covers the whole `GROUP BY`**, so a `ROLLUP` renders that way only when it is the entire clause and its items are plain expressions, and never beside `ORDER BY`, which MariaDB refuses (*Incorrect usage of CUBE/ROLLUP and ORDER BY*). **`NULLS FIRST` and `NULLS LAST` are emulated** by sorting on `expr IS NULL` first, `DESC` or `ASC`, so under `prepare()` a value in the expression binds twice. **A `FULL JOIN` is refused rather than rendered**: MariaDB has no full outer join and reads `FULL` as an alias for the table before it, so `a FULL JOIN b USING (id)` runs as an inner join and returns its rows without an error ([MDEV-13648](https://jira.mariadb.org/browse/MDEV-13648) tracks the join). **`SET DEFAULT` on a foreign key is refused for the same reason**: MariaDB creates the constraint with no error and no warning, and records `RESTRICT`. The MariaDB columns were measured by executing each feature against MariaDB 11.8 and 13.1. 13.1 also accepts `RETURNING` on UPDATE, which no dialect here renders yet. **The PostgreSQL dialects refuse what PostgreSQL 17 rejects**: `DO UPDATE` without a conflict target, `IF NOT EXISTS` on a view, where `orReplace()` is its form, a rename that is not the one operation of its `ALTER TABLE`, and `ORDER BY` or `LIMIT` on UPDATE and DELETE. A targetless `DO NOTHING` stays, as PostgreSQL accepts it.

**The SQLite column was measured on SQLite 3.40, 3.46 and 3.54**, and the SQLite dialect refuses
what the oldest of them rejects. `ORDER BY` and `LIMIT` on UPDATE and DELETE are refused although
the two Debian builds accept them: they exist only where SQLite was compiled with
`SQLITE_ENABLE_UPDATE_DELETE_LIMIT`, which Alpine's 3.54 was not, so a statement that ran on one
machine would fail on the next. 3.54 also adds and drops a `CHECK` constraint through
`ALTER TABLE`, which the dialect refuses with the rest of `ADD` and `DROP CONSTRAINT`.
`autoIncrement()` is refused on a column that is not the whole primary key, which SQLite rejects,
and beside a default, which SQLite ignores. `REGEXP` renders, and runs only where the application
has registered a `regexp()` function: SQLite parses the operator and implements nothing behind it.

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

MariaDB has no schema namespace independent of the database. The dialect flattens any `schema.table` reference to `schema_table`:

```php
Select::create()->from('reporting.events')->toSql(new MariaDbDialect());
// SELECT * FROM `reporting_events`

Expr::ref('reporting.events.id')->toSql(new MariaDbDialect());
// `reporting_events`.`id`
```

Schema-level DDL (`CREATE SCHEMA reporting`) is rejected with `UnsupportedFeatureException` — the simulation is a naming convention for tables, not a physical schema.

Two `Dialect` hooks drive this and are available for any dialect to override:

```php
new MariaDbDialect()->resolveTableName('reporting.events');           // reporting_events
new PostgresDialect()->resolveTableName('reporting.events');          // reporting.events
new MariaDbDialect()->resolveColumnReference('reporting.events.id');  // reporting_events.id
new PostgresDialect()->resolveColumnReference('reporting.events.id'); // reporting.events.id
```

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

1. Create `src/Dialect/<Vendor>/<Vendor>Dialect.php` extending `DefaultDialect` (or another existing dialect).
2. If the vendor uses different identifier quoting or string escaping, override `quoteIdentifier()`, `quoteSingleIdentifier()` and `quoteValue()` on the dialect itself, `columnType()` if it names column types differently, and `dateTimeLiteral()` if it writes a date and time differently, as `PostgresDialect` does.
3. For each component whose rendering deviates, create a renderer in `src/Dialect/<Vendor>/Renderer/` extending the matching default renderer, then override the protected `xxxRenderer()` accessor on the dialect to wire it in.
4. Add unit tests under `tests/Unit/Dialect/` — both vendor-specific assertions and a dialect-propagation case to make sure nested expressions inherit the dialect.
5. Register the scheme in `src/Dialect/Dsn/DsnParser.php` if you want DSN-based selection.

[Renderers](renderers.md) has the composition model: every renderer, the accessor that wires it in, and what each engine overrides.

[↑ Back to top](#)

## Default dialect singleton

`Dialect::default()` returns a process-wide singleton — the same instance every time. `__toString()` on every builder uses it. To avoid mutating the singleton when running prepared statements, call `withBinder()` (which clones the dialect and resets renderer caches on the clone). End users typically don't call this directly — `prepare()` does.

[↑ Back to top](#)
