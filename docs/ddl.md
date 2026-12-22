[← Docs index](README.md)

# DDL — Schema definition

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Common\Enum\CheckOption;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;
```

Each DDL builder has factory methods for the statement variant it can emit:

| Builder | Factories | Notes |
|---------|-----------|-------|
| `Table` | `create()`, `alter()`, `drop()`, `truncate()` | CREATE / ALTER queue operations; DROP / TRUNCATE carry modifiers |
| `View` | `create()`, `drop()` | |
| `Index` | `create()`, `drop()` | The name is one identifier, dots included; the schema goes on `->table()`, which DROP on MariaDB requires |
| `Sequence` | `create()`, `alter()`, `drop()` | `alter()` enables `restart()` |
| `Schema` | `create()`, `alter()`, `drop()` | On MariaDB simulated as table-name prefixing — see [Dialects](dialects.md) |

Constraint builders (`PrimaryKey`, `UniqueKey`, `ForeignKey`, `Check`) have only `create()`; the constraint name is optional (omit for unnamed) and they're added to a `Table` via `->constraint()` / `->constraints()`.

## Contents

- [Data types](#data-types)
- [CREATE TABLE](#create-table)
- [ALTER TABLE](#alter-table)
- [DROP / TRUNCATE TABLE](#drop--truncate-table)
- [Constraints](#constraints)
- [VIEW](#view)
- [SEQUENCE](#sequence)
- [INDEX](#index)
- [SCHEMA](#schema)

[↑ Back to top](#)

## Data types

`DataType` enum cases — pass to `Column::create()`:

```
Char, VarChar, TinyText, Text, MediumText, LongText
TinyInt, SmallInt, MediumInt, Int, BigInt
Decimal, Float, Double
Boolean
Date, Time, DateTime, Timestamp, Year
TinyBlob, Blob, MediumBlob, LongBlob
Json, Uuid
```

`->length(n)` renders `TYPE(n)` on any type: `VarChar` and `Char` need it, and on `Decimal` it sets the precision alone, as no method sets a scale yet. `Uuid` is rendered as native `UUID` on Postgres / default, as `BINARY(16)` on MariaDB and as `TEXT` on SQLite — see [Dialects — UUID](dialects.md#uuid-simulation).

[↑ Back to top](#)

## CREATE TABLE

```php
$table = Table::create('users')
    ->column(Column::create('id', DataType::BigInt)->autoIncrement()->nullable(false))
    ->column(Column::create('email', DataType::VarChar)->length(255)->nullable(false))
    ->column(Column::create('created_at', DataType::DateTime)->default(Expr::raw('NOW()')))
    ->constraint(PrimaryKey::create()->columns(['id']))
    ->constraint(UniqueKey::create('uq_users_email')->columns(['email']));

echo $table;
// CREATE TABLE `users` (`id` BIGINT NOT NULL AUTO_INCREMENT, `email` VARCHAR(255) NOT NULL,
//   `created_at` DATETIME NULL DEFAULT NOW(), PRIMARY KEY (`id`),
//   CONSTRAINT `uq_users_email` UNIQUE (`email`))
```

Use `columns(...)`, `constraints(...)` and `indexes(...)` to pass several at once.

An index added with `index()` or `indexes()` renders inside the definition, as `[UNIQUE] INDEX name (columns)`, so the table stays one statement and the index needs no `table()` of its own. One that names another table, or that drops, is refused. PostgreSQL and SQLite have no index inside `CREATE TABLE`, and their dialects refuse one: create it with [`Index::create()`](#index) after the table instead.

```php
Table::create('orders')
    ->column(Column::create('user_id', DataType::Int))
    ->index(Index::create('idx_user')->columns(['user_id']));
// CREATE TABLE `orders` (`user_id` INT NULL, INDEX `idx_user` (`user_id`))
```

### Column options

```php
Column::create('id', DataType::Int)
    ->nullable(false)         // NOT NULL
    ->autoIncrement()         // AUTO_INCREMENT (default true)
    ->default(0)              // DEFAULT 0 (scalar) or DEFAULT NOW() (expression)
    ->primaryKey();
// `id` INT NOT NULL DEFAULT 0 AUTO_INCREMENT PRIMARY KEY — the last, an inline PRIMARY KEY

Column::create('email', DataType::VarChar)->length(255);     // `email` VARCHAR(255) NULL
Column::create('balance', DataType::Decimal)->length(15);    // `balance` DECIMAL(15) NULL — for some types the length is the precision

$seq = Sequence::create('seq');
Column::create('id', DataType::BigInt)->sequence($seq);
// default:    `id` BIGINT NULL DEFAULT NEXT VALUE FOR `seq`
// PostgreSQL: "id" BIGINT NULL DEFAULT nextval('"seq"')
```

`default()` accepts scalars (wrapped in `Expr::val()`), expressions (`Expr::raw('NOW()')`), or sequence-bound expressions via `->sequence(Sequence)`.

### On PostgreSQL

The PostgreSQL dialects render columns in PostgreSQL's own terms, since PostgreSQL rejects MySQL's:

| `DataType` | PostgreSQL |
|------------|------------|
| `TinyInt`, `Year` | `SMALLINT` |
| `MediumInt` | `INT` |
| `Float` | `REAL`, as a bare `FLOAT` there is double precision |
| `Double` | `DOUBLE PRECISION` |
| `TinyText`, `MediumText`, `LongText` | `TEXT` |
| `TinyBlob`, `Blob`, `MediumBlob`, `LongBlob` | `BYTEA` |
| `DateTime` | `TIMESTAMP` |

Every other type keeps its name. `->length(n)` renders only on `Char`, `VarChar`, `Decimal`, `Time`, `Timestamp` and `DateTime`, where PostgreSQL takes a modifier, and is refused on any other type: PostgreSQL rejects `INT(11)` and `TEXT(10)`. `autoIncrement()` renders an identity column, `GENERATED BY DEFAULT AS IDENTITY`, which is `NOT NULL` whatever the column declares and takes no `DEFAULT`.

```php
Column::create('id', DataType::Int)->autoIncrement()->primaryKey()->toSql(new PostgresDialect());
// "id" INT NOT NULL GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY
```

### On SQLite

SQLite takes any type name, and reads from it how the column converts what it stores. The SQLite dialect keeps every type's name but three:

| Column | SQLite |
|--------|--------|
| an integer type with `autoIncrement()` | `INTEGER`, the one name `AUTOINCREMENT` goes with |
| `Json` | `TEXT`, as SQLite reads `JSON` as numeric and would return the text `1.10` as the number 1.1 |
| `Uuid` | `TEXT`, for the same reason: a UUID of 32 decimal digits would come back as a float |

A length is part of the name and nothing more: `VARCHAR(255)` stores a longer string, and `DECIMAL(10)` stores a float rather than an exact number.

**`autoIncrement()` needs the column to be the whole primary key**, as SQLite auto-increments only an `INTEGER PRIMARY KEY`. A one-column `PrimaryKey` constraint on the column becomes its `PRIMARY KEY`. Any other `autoIncrement()` is refused, and so is one beside a default, which SQLite would ignore:

```php
Table::create('users')
    ->column(Column::create('id', DataType::BigInt)->autoIncrement())
    ->column(Column::create('email', DataType::VarChar)->length(255)->nullable(false))
    ->column(Column::create('created_at', DataType::DateTime)->default(Expr::raw('CURRENT_TIMESTAMP')))
    ->constraint(PrimaryKey::create()->columns(['id']))
    ->toSql(new SqliteDialect());
// CREATE TABLE `users` (`id` INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT, `email` VARCHAR(255) NOT NULL,
//   `created_at` DATETIME NULL DEFAULT (CURRENT_TIMESTAMP))
```

**Every column of a primary key renders `NOT NULL`**, whatever it declares. SQLite, alone among these engines, lets a primary key hold NULL unless the column says otherwise, and a column here is nullable until `nullable(false)`. **A default that is not a literal goes in parentheses**, the form SQLite takes for an expression; a literal renders bare. SQLite still refuses a default that is an expression in an `ADD COLUMN` on a table that has rows.

[↑ Back to top](#)

## ALTER TABLE

```php
Table::alter('users')
    ->addColumn(Column::create('phone', DataType::VarChar)->length(20))
    ->modifyColumn(Column::create('email', DataType::VarChar)->length(320)->nullable(false))
    ->renameColumn('email_address', 'email')
    ->dropColumn('legacy_flag')
    ->addColumn(Column::create('updated_at', DataType::DateTime))
    ->constraint(ForeignKey::create('fk_users_role')->columns(['role_id'])->references('roles', ['id']))
    ->dropConstraint('uq_legacy')
    ->renameTo('app_users');
// ALTER TABLE `users`
//   ADD COLUMN `phone` VARCHAR(20) NULL,
//   MODIFY COLUMN `email` VARCHAR(320) NOT NULL,
//   ...
//   RENAME TO `app_users`
```

In ALTER mode, `column()` and `constraint()` are aliases for the `addColumn()` / `addConstraint()` variants, and `index()` adds `ADD INDEX name (columns)`, which PostgreSQL refuses for the same reason as in CREATE. Calling ALTER-only methods (`dropColumn`, `renameColumn`, `renameTo`, `modifyColumn`, `dropConstraint`) on a `Table::create()` builder throws.

PostgreSQL has no `MODIFY COLUMN`, so on its dialects `modifyColumn()` becomes the three changes that redefine the same properties: the type, `NOT NULL` set or dropped, and the default set or dropped, as `MODIFY COLUMN` drops a default it does not restate.

```php
Table::alter('users')->modifyColumn(Column::create('email', DataType::VarChar)->length(320)->nullable(false))->toSql(new PostgresDialect());
// ALTER TABLE "users" ALTER COLUMN "email" TYPE VARCHAR(320), ALTER COLUMN "email" SET NOT NULL, ALTER COLUMN "email" DROP DEFAULT
```

A change PostgreSQL cannot cast automatically, such as `TEXT` to `INT`, needs a `USING` clause, which the builder does not render. Making a column an identity or a primary key through `modifyColumn()` is refused there, as each is an operation of its own.

PostgreSQL also takes a rename only as the one operation of its `ALTER TABLE`, so its dialects refuse `renameColumn()` or `renameTo()` beside any other operation. Give each rename a `Table::alter()` of its own.

SQLite takes one operation per `ALTER TABLE`, of four kinds: `addColumn()`, `dropColumn()`, `renameColumn()` and `renameTo()`. Its dialect refuses a second operation, `modifyColumn()`, `addConstraint()`, `dropConstraint()` and `index()`, for which SQLite's way is to build a new table and copy the rows, and an added column that is a primary key. SQLite 3.54 adds and drops a `CHECK` constraint, which the dialect still refuses, as the versions before it reject one. `renameTo()` takes a name without a schema, as SQLite renames a table inside its own database.

[↑ Back to top](#)

## DROP / TRUNCATE TABLE

```php
Table::drop('users')->ifExists()->cascade();
// DROP TABLE IF EXISTS `users` CASCADE

Table::truncate('users')->restartIdentity()->cascade();
// TRUNCATE TABLE `users` RESTART IDENTITY CASCADE
```

Modifiers: `ifExists()`, `cascade()` / `restrict()` (mutually exclusive), `restartIdentity()` / `continueIdentity()` (mutually exclusive, TRUNCATE only).

MariaDB rejects PostgreSQL-only TRUNCATE modifiers (`RESTART IDENTITY`, `CONTINUE IDENTITY`, `CASCADE`, `RESTRICT`) with `UnsupportedFeatureException`.

SQLite has no TRUNCATE, so its dialect renders `DELETE FROM`, which empties the table and leaves an `AUTOINCREMENT` counter where it was. `continueIdentity()` therefore renders the same, and `restartIdentity()` is refused, as are `cascade()` and `restrict()` on TRUNCATE and on DROP TABLE:

```php
Table::truncate('events')->toSql(new SqliteDialect());
// DELETE FROM `events`
```

[↑ Back to top](#)

## Constraints

### PrimaryKey

```php
PrimaryKey::create()->columns(['id']);
// PRIMARY KEY (`id`)

PrimaryKey::create('pk_users_id')->columns(['id']);
// CONSTRAINT `pk_users_id` PRIMARY KEY (`id`)

PrimaryKey::create()->columns(['tenant_id', 'id']);
// PRIMARY KEY (`tenant_id`, `id`) — composite
```

### UniqueKey

```php
UniqueKey::create('uq_users_email')->columns(['email']);
// CONSTRAINT `uq_users_email` UNIQUE (`email`)

// PostgreSQL 15 and later: NULLS [NOT] DISTINCT
UniqueKey::create('uq_users_email')->columns(['email'])->nullsNotDistinct();
// CONSTRAINT `uq_users_email` UNIQUE NULLS NOT DISTINCT (`email`)
```

`nullsDistinct()` / `nullsNotDistinct()` are accepted on the default dialect and on PostgreSQL from 15, through a dialect given that version or a later one; rejected by a PostgreSQL dialect for an earlier version or for none, on MariaDB and on SQLite.

### ForeignKey

```php
ForeignKey::create('fk_users_role_id')
    ->columns(['role_id'])
    ->references('roles', ['id'])
    ->onDelete(ForeignKeyAction::CASCADE)
    ->onUpdate(ForeignKeyAction::RESTRICT);
// CONSTRAINT `fk_users_role_id` FOREIGN KEY (`role_id`)
//   REFERENCES `roles` (`id`) ON DELETE CASCADE ON UPDATE RESTRICT
```

`ForeignKeyAction` cases: `CASCADE`, `RESTRICT`, `SET_NULL`, `SET_DEFAULT`, `NO_ACTION`. The MariaDB dialects refuse `SET_DEFAULT`, which MariaDB takes without an error and runs as `RESTRICT`. The SQLite dialect refuses a parent table named with a schema, as SQLite keeps a foreign key inside one database.

### Check

```php
Check::create('chk_users_age')->condition(Expr::binary('age', Binary::Ge, 0));
// CONSTRAINT `chk_users_age` CHECK ((`age` >= 0))

Check::create()->condition('LENGTH(email) > 5');
// CHECK (LENGTH(email) > 5)
```

Accepts a string (passed through verbatim, inside the `CHECK (...)`) or any `ExpressionInterface`.

[↑ Back to top](#)

## VIEW

```php
$body = Select::create()
    ->select('id', 'name')
    ->from('users')
    ->where(Expr::binary('active', Binary::Eq, 1));

View::create('active_users')
    ->orReplace()
    ->query($body);
// CREATE OR REPLACE VIEW `active_users` AS SELECT ...

View::create('active_users')
    ->ifNotExists()
    ->columns('id', 'name')                       // explicit column-name list
    ->query($body)
    ->withCheckOption(CheckOption::CASCADED);
// CREATE VIEW IF NOT EXISTS `active_users` (`id`, `name`) AS SELECT ... WITH CASCADED CHECK OPTION

View::drop('active_users')->ifExists();
// DROP VIEW IF EXISTS `active_users`
```

`orReplace()` and `ifNotExists()` are mutually exclusive. `temporary()` emits `CREATE TEMPORARY VIEW`, which the MariaDB dialects refuse, as MariaDB has no temporary views. The PostgreSQL dialects refuse `ifNotExists()` on a view, which PostgreSQL has no form of; `orReplace()` is the form it takes. The SQLite dialect refuses `orReplace()`, which SQLite has no form of, `withCheckOption()`, as a view there cannot be written through, and `cascade()` and `restrict()` on DROP VIEW.

The body is a `Select`, or a set operation ([A set as a relation](set-operations.md#a-set-as-a-relation)).

[↑ Back to top](#)

## SEQUENCE

```php
Sequence::create('order_id_seq')
    ->startWith(1000)
    ->incrementBy(1)
    ->minValue(1000)
    ->noMaxValue()
    ->cache(20)
    ->cycle();
// CREATE SEQUENCE `order_id_seq` START WITH 1000 INCREMENT BY 1 MINVALUE 1000 NO MAXVALUE CACHE 20 CYCLE

// Use as a column default
$seq = Sequence::create('order_id_seq');
Table::create('orders')
    ->column(Column::create('id', DataType::BigInt)->nullable(false)->sequence($seq));

// ALTER (enables restart())
Sequence::alter('order_id_seq')->restart(5000);
// ALTER SEQUENCE `order_id_seq` RESTART WITH 5000
Sequence::alter('order_id_seq')->restart();  // ALTER SEQUENCE `order_id_seq` RESTART — from its original START WITH

Sequence::drop('order_id_seq')->ifExists()->cascade();
// DROP SEQUENCE IF EXISTS `order_id_seq` CASCADE
```

Each bound has its opposite, and setting one clears the other: `minValue()` and `noMinValue()`, `maxValue()` and `noMaxValue()`, `cache()` and `noCache()`, `cycle()` and `noCycle()`.

```php
Sequence::create('ticket_seq')->noMinValue()->maxValue(9999)->noCache()->noCycle();
// CREATE SEQUENCE `ticket_seq` NO MINVALUE MAXVALUE 9999 NO CACHE NO CYCLE
```

The last two change with the dialect: MariaDB takes `NOCACHE` and `NOCYCLE`, and PostgreSQL takes `CACHE 1` in place of `NO CACHE`. On DROP, the MariaDB dialects refuse `cascade()` and `restrict()`, which MariaDB rejects on a sequence.

`nextVal()` returns a `NextValue` expression, suitable as a DEFAULT (`Column::sequence($seq)`) or in any other expression, which each dialect spells its own way: `` NEXT VALUE FOR `order_id_seq` `` on the default dialect and MariaDB, `nextval('"order_id_seq"')` on PostgreSQL, which has no `NEXT VALUE FOR`. The name is quoted when the expression renders, never bound.

SQLite has no sequences, and its dialect refuses every sequence statement and `nextVal()`. An `autoIncrement()` primary key is SQLite's form.

[↑ Back to top](#)

## INDEX

```php
Index::create('idx_users_email')
    ->table('users')
    ->columns(['email']);
// CREATE INDEX `idx_users_email` ON `users` (`email`)

Index::create('idx_users_email')
    ->table('users')
    ->columns(['email'])
    ->unique();
// CREATE UNIQUE INDEX `idx_users_email` ON `users` (`email`)

Index::drop('idx_users_email')->ifExists()->cascade();
// DROP INDEX IF EXISTS `idx_users_email` CASCADE
```

**An index's name is one identifier**, quoted whole, a dot in it included. An index lives in its table's schema, so the schema goes on `table()`, and each dialect writes it where its engine takes it:

```php
Index::create('rep.ix')->table('events')->columns(['kind']);
// CREATE INDEX `rep.ix` ON `events` (`kind`)
```

**MariaDB** requires `DROP INDEX` to name the parent table:

```php
Index::drop('idx_users_email')->table('users');
// MariaDB:  DROP INDEX `idx_users_email` ON `users`
```

Without `->table()`, MariaDB's renderer throws. MariaDB also rejects `cascade()` on `DROP INDEX`.

**SQLite** takes an index's schema before the index's name and rejects one before its table, since the index lives in the database its table does. The SQLite dialect moves the table's schema there, on CREATE and on DROP, and refuses `cascade()`:

```php
Index::create('ix_kind')->table('rep.events')->columns(['kind'])->toSql(new SqliteDialect());
// CREATE INDEX `rep`.`ix_kind` ON `events` (`kind`)
```

**PostgreSQL** keeps an index in its table's schema. It takes the schema on the table in CREATE INDEX, where the index's name cannot carry one, and before the index's name in DROP INDEX, which names no table. Dropped by its name alone, an index is looked for along the search path, where an index of the same name in another schema can come first. So the PostgreSQL dialects write the table's schema before the index's name on DROP:

```php
Index::create('ix_kind')->table('rep.events')->columns(['kind'])->toSql(new PostgresDialect());
// CREATE INDEX "ix_kind" ON "rep"."events" ("kind")

Index::drop('ix_kind')->table('rep.events')->toSql(new PostgresDialect());
// DROP INDEX "rep"."ix_kind"
```

[↑ Back to top](#)

## SCHEMA

```php
Schema::create('reporting')->ifNotExists()->authorization('analytics');
// CREATE SCHEMA IF NOT EXISTS `reporting` AUTHORIZATION `analytics`

Schema::drop('legacy')->ifExists()->cascade();
// DROP SCHEMA IF EXISTS `legacy` CASCADE

Schema::alter('old_name')->renameTo('new_name');
// ALTER SCHEMA `old_name` RENAME TO `new_name`
```

MariaDB has no schema namespace independent of the database, so the `MariaDbDialect` rejects `CREATE/DROP/ALTER SCHEMA` with `UnsupportedFeatureException`. **Table references** through a `schema.table` identifier are silently flattened to `schema_table` on MariaDB — see [Dialects — Schema simulation](dialects.md#schema-simulation-mariadb).

SQLite's schema is a database attached with `ATTACH DATABASE`, so the `SqliteDialect` rejects schema DDL as well, and passes a `schema.table` name through — see [Dialects — Attached databases](dialects.md#attached-databases-sqlite).

[↑ Back to top](#)
