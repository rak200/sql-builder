[← Docs index](README.md)

# DDL — Schema definition

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Common\Enum\CheckOption;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\AlterAlgorithm;
use Rak200\SqlBuilder\Ddl\Enum\AlterLock;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;
```

Each DDL builder has factory methods for the statement variant it can emit:

| Builder | Factories | Notes |
|---------|-----------|-------|
| `Table` | `create()`, `alter()`, `drop()`, `truncate()` | CREATE / ALTER queue operations; DROP / TRUNCATE carry modifiers; `toStatements()` renders what an engine takes in more than one statement |
| `View` | `create()`, `drop()` | |
| `Index` | `create()`, `drop()` | The name is one identifier, dots included; the schema goes on `->table()`, which DROP on MariaDB requires |
| `Sequence` | `create()`, `alter()`, `drop()` | `alter()` enables `restart()` |
| `EnumType` | `create()`, `alter()`, `drop()` | `alter()` makes one change; refused on MariaDB, which keeps the values in each column, and on SQLite |
| `Schema` | `create()`, `alter()`, `drop()` | Refused on MariaDB, where a schema is a prefix of a table's name, or a database — see [Dialects](dialects.md#schema-simulation-mariadb) |
| `Grant`, `Revoke` | `create()` | Takes the privileges; refused on SQLite, which has no users |

Constraint builders (`PrimaryKey`, `UniqueKey`, `ForeignKey`, `Check`) have only `create()`; the constraint name is optional (omit for unnamed) and they're added to a `Table` via `->constraint()` / `->constraints()`.

Each builder in the table is a [`Statement`](statements.md), the type for code that renders a builder it did not build, and gives `reverse()`, the statement that undoes it, which [Migrations](migrations.md) describes. `Schema::diff()` compares two definitions of a table and gives the `ALTER TABLE` between them, which [Schema diff](schema-diff.md) describes.

## Contents

- [Data types](#data-types)
- [CREATE TABLE](#create-table)
- [ALTER TABLE](#alter-table)
- [DROP / TRUNCATE TABLE](#drop--truncate-table)
- [Constraints](#constraints)
- [VIEW](#view)
- [SEQUENCE](#sequence)
- [Enumerated TYPE](#enumerated-type)
- [INDEX](#index)
- [SCHEMA](#schema)
- [GRANT and REVOKE](#grant-and-revoke)

[↑ Back to top](#)

## Data types

`DataType` enum cases — pass to `Column::create()`:

```
Char, VarChar, TinyText, Text, MediumText, LongText
Enum, Set
TinyInt, SmallInt, MediumInt, Int, BigInt
Decimal, Float, Double
Boolean
Date, Time, DateTime, Timestamp, TimestampTz, Year
TinyBlob, Blob, MediumBlob, LongBlob
Json, Jsonb, Uuid
```

`->length(n)` renders `TYPE(n)` on any type, and `VarChar` and `Char` need it. **`->precision(p, s)`** sets the same number as a precision, and beside it a `Decimal`'s scale: `DECIMAL(15,2)` holds 15 digits, 2 of them after the point. A scale goes on a `Decimal` alone, and a `Decimal` takes a precision of 1 or more, as MariaDB reads `DECIMAL(0)` as `DECIMAL(10)` and PostgreSQL rejects it:

```php
Column::create('price', DataType::Decimal)->precision(15, 2);    // `price` DECIMAL(15,2) NULL
Column::create('at', DataType::Timestamp)->precision(3);         // `at` TIMESTAMP(3) NULL — milliseconds
Column::create('name', DataType::VarChar)->precision(20, 2);     // InvalidArgumentException: A scale goes on a DECIMAL column alone, and name is VARCHAR.
```

MariaDB and PostgreSQL round a value to the scale, half away from zero, so `1.005` is stored as `1.01`, and both reject a value too large for the precision. SQLite stores the value it is given, as [below](#on-sqlite).

`Uuid` is rendered as native `UUID` on Postgres / default, as `BINARY(16)` on MariaDB, or as [its own `UUID`](dialects.md#mariadbs-own-uuid-type) where the dialect is told to, and as `TEXT` on SQLite — see [Dialects — UUID](dialects.md#uuid-simulation). `Jsonb` and `TimestampTz` are PostgreSQL's names, and the other engines take the type of their own that is closest:

| `DataType` | PostgreSQL | MariaDB | SQLite |
|------------|------------|---------|--------|
| `Jsonb` | `JSONB`, stored parsed: it keeps the last of two equal keys, and orders the keys | `JSON`, text that MariaDB checks with `JSON_VALID()` | `TEXT`, as `Json` is |
| `TimestampTz` | `TIMESTAMPTZ` | `TIMESTAMP` | `TIMESTAMPTZ`, a name SQLite reads as numeric, as it reads `TIMESTAMP` |

**A `TimestampTz` is a point in time on PostgreSQL and MariaDB**: each keeps it in UTC, and reads it in the session's time zone. MariaDB differs in two ways, measured on 12.3 and 13.1:

- **It takes no offset.** MariaDB rejects `'2024-01-01 10:00:00+05:00'`, which PostgreSQL reads, so write a value in the session's time zone.
- **It ends in 2106.** MariaDB rejects a value after `'2106-02-07 06:28:15'` in UTC, in a `Timestamp` as in a `TimestampTz`.

PostgreSQL's `TIMESTAMP`, which a `Timestamp` renders, is a date and a time of day without a time zone, as a `DateTime` is.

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

An index added with `index()` or `indexes()` renders inside the definition, as `[UNIQUE] INDEX name (columns)`, so the table stays one statement and the index needs no `table()` of its own. One that names another table, or that drops, is refused. PostgreSQL and SQLite have no index inside `CREATE TABLE`, so `toSql()` refuses one on their dialects.

```php
Table::create('orders')
    ->column(Column::create('user_id', DataType::Int))
    ->index(Index::create('idx_user')->columns(['user_id']));
// CREATE TABLE `orders` (`user_id` INT NULL, INDEX `idx_user` (`user_id`))
```

### Statements

**`toStatements()` renders what a table takes on a dialect, as a list of statements to run in order.** It is one statement on MariaDB. PostgreSQL and SQLite take the table and then a `CREATE INDEX` for each index, in its table's schema, and PostgreSQL a `COMMENT ON` for each [comment](#comments--comment) before them. A loop over the list runs a table on any of the three, and [any other statement](statements.md), whose list holds one:

```php
$orders = Table::create('orders')
    ->column(Column::create('user_id', DataType::Int))
    ->index(Index::create('idx_user')->columns(['user_id']))
    ->ifNotExists();

$orders->toStatements(new MariaDbDialect());
// ['CREATE TABLE IF NOT EXISTS `orders` (`user_id` INT NULL, INDEX `idx_user` (`user_id`))']

$orders->toStatements(new PostgresDialect());
// ['CREATE TABLE IF NOT EXISTS "orders" ("user_id" INT NULL)',
//   'CREATE INDEX IF NOT EXISTS "idx_user" ON "orders" ("user_id")']
```

**`ifNotExists()` writes `CREATE TABLE IF NOT EXISTS`**, and goes on each index that is a statement of its own, so the statements run again create nothing. Where the table exists, MariaDB, which takes the indexes inside the table, creates none of them. PostgreSQL and SQLite create any index that is missing. A `COMMENT ON` takes no guard on PostgreSQL, so it runs on the table that exists and gives it the comment. An index's own `ifNotExists()` writes nothing inside `CREATE TABLE`, which MariaDB rejects it in and where an index is as new as its table. The other statements ignore it.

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

**A column marked `primaryKey()` renders `NOT NULL`**, whatever it declares; any other column is nullable until `nullable(false)`. PostgreSQL rejects a key written `NULL PRIMARY KEY`, which MariaDB builds as `NOT NULL`:

```php
Column::create('code', DataType::Char)->length(2)->primaryKey();    // `code` CHAR(2) NOT NULL PRIMARY KEY
```

### Character set of a table — `charset()`

`Table::charset()` gives a table the character set, and the collation, that each text column takes where it names none of its own. `DataType::isText()` tells which types those are: the strings, `ENUM` and `SET`. MariaDB has them on a table. One that names none takes its database's, which differs from one server to another:

```php
$notes = Table::create('notes')
    ->column(Column::create('title', DataType::VarChar)->length(80))
    ->column(Column::create('code', DataType::Char)->length(4)->charset('ascii'))
    ->charset('utf8mb4', 'utf8mb4_unicode_ci');
// CREATE TABLE `notes` (`title` VARCHAR(80) NULL, `code` CHAR(4) CHARACTER SET `ascii` NULL) CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`
```

**In `ALTER TABLE` it changes what the columns to come take, and no column the table has**, but for one that the same `ALTER TABLE` redefines without a character set of its own. MariaDB then writes the old one on each column that stays. [`Schema::diff()`](schema-diff.md) redefines every column that takes the table's, which converts the table. Given `from`, and `fromCollation` beside it, the change can be [reversed](migrations.md#undoing-an-alter-table):

```php
Table::alter('notes')
    ->charset('utf8mb4', 'utf8mb4_bin', from: 'latin1')
    ->modifyColumn(Column::create('title', DataType::VarChar)->length(80));
// ALTER TABLE `notes` CHARACTER SET `utf8mb4` COLLATE `utf8mb4_bin`, MODIFY COLUMN `title` VARCHAR(80) NULL
```

PostgreSQL and SQLite have one character set for the whole database, and their dialects refuse `charset()`. A [collation](#attributes--unsigned-charset-collation-onupdatecurrenttimestamp) goes on a column on all three.

### `ENUM` and `SET` — `values()`

`values()` gives the values that a column of the type `Enum` takes one of, and one of the type `Set` any number of. MariaDB has both, and the default dialect renders them as MariaDB does:

```php
Column::create('status', DataType::Enum)->values(['new', 'paid', 'void'])->nullable(false)->default('new');
// `status` ENUM('new', 'paid', 'void') NOT NULL DEFAULT 'new'
Column::create('rights', DataType::Set)->values(['read', 'write'])->toSql(new MariaDbDialect());
// `rights` SET('read', 'write') NULL
```

**The column sorts by the order of the list**, not as text, so [`Schema::diff()`](schema-diff.md) takes a list in another order for a change. MariaDB refuses a value that is not in the list in its default strict mode. **Restate the whole list in `modifyColumn()`**, to add a value as for any other change:

```php
$status = static fn (string ...$values): Column => Column::create('status', DataType::Enum)->values(array_values($values));

Table::alter('orders')->modifyColumn($status('new', 'paid', 'void', 'sent'), from: $status('new', 'paid', 'void'));
// ALTER TABLE `orders` MODIFY COLUMN `status` ENUM('new', 'paid', 'void', 'sent') NULL
```

Rendering refuses either type with no values, a value given twice, a length beside them, and values on any other type. Three things are MariaDB's own:

- **It drops the spaces a value ends with**, without a word, so its dialect refuses such a value.
- **A value of a `Set` holds no comma**, which parts one from the next in what the column holds, and MariaDB rejects one that does.
- **It shows a character beyond U+FFFF, such as an emoji, as `?`** in `SHOW CREATE TABLE` and `information_schema`, though the column takes it and gives it back.

**PostgreSQL and SQLite have neither in a column's definition.** On PostgreSQL an `Enum` is of a [type apart from the table](#enumerated-type), which `enumType()` names, so its dialect refuses one that names none, and refuses a `Set`. SQLite's refuses both. A `VarChar` with a [`Check`](#constraints) holds a column to a list on all three, and sorts as text:

```php
Table::create('orders')
    ->column(Column::create('status', DataType::VarChar)->length(10)->nullable(false))
    ->constraint(Check::create('ck_orders_status')->condition(Expr::in('status', ['new', 'paid', 'void'])))
    ->toSql(new PostgresDialect());
// CREATE TABLE "orders" ("status" VARCHAR(10) NOT NULL, CONSTRAINT "ck_orders_status" CHECK (("status" IN ('new', 'paid', 'void'))))
```

### Attributes — `unsigned()`, `charset()`, `collation()`, `onUpdateCurrentTimestamp()`

MariaDB keeps four more attributes in a column's definition, and the default dialect renders them as MariaDB does:

```php
Column::create('visits', DataType::Int)->unsigned();
// `visits` INT UNSIGNED NULL
Column::create('code', DataType::VarChar)->length(20)->charset('ascii')->collation('ascii_bin');
// `code` VARCHAR(20) CHARACTER SET `ascii` COLLATE `ascii_bin` NULL
Column::create('updated_at', DataType::DateTime)->precision(3)->default(Expr::raw('CURRENT_TIMESTAMP(3)'))->onUpdateCurrentTimestamp();
// `updated_at` DATETIME(3) NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3)
```

**Restate them in `modifyColumn()`.** MariaDB's `MODIFY COLUMN` redefines the column whole, so a change that leaves one of them out takes it off the column, mostly without a warning. A column that was `ascii_bin` and comes back without its collation finds `A` where it is asked for `a`:

```php
Table::alter('coupons')->modifyColumn(Column::create('code', DataType::VarChar)->length(20)->charset('ascii')->collation('ascii_bin'))->toSql(new MariaDbDialect());
// ALTER TABLE `coupons` MODIFY COLUMN `code` VARCHAR(20) CHARACTER SET `ascii` COLLATE `ascii_bin` NULL
```

- **`unsigned()` goes on a number**: an integer type, `Decimal`, `Float` or `Double`. PostgreSQL and SQLite have no unsigned number, and their dialects refuse it; SQLite would take the word and store a negative value all the same. A `Check` keeps negative values out on either.
- **`charset()` and `collation()` go on a text**: `Char`, `VarChar`, `Text` and its other sizes, `Enum` and `Set`. A collation alone brings its character set on MariaDB. PostgreSQL and SQLite have one character set for the whole database, and their dialects refuse `charset()`.
- **`onUpdateCurrentTimestamp()` goes on a `DateTime`, a `Timestamp` or a `TimestampTz`**, and on no generated column. An `UPDATE` that changes the row then sets the column, unless it gives the column a value. PostgreSQL and SQLite do this with a trigger, and their dialects refuse it.

Each is refused on any other type, on every dialect. MariaDB takes some of them there and does something else: it drops a collation from an `INT` or a `DATETIME` without a word, and makes a `BLOB` that has one a `TEXT`.

**A collation is the one that every engine has, under names of its own.** PostgreSQL keeps one in a schema, so a dot in the name parts the two, and one that is part of the name is [escaped](names.md). PostgreSQL changes a collation with the type, so `modifyColumn()` writes both there, and given `from` it leaves both out where neither changes. It has none for an `Enum`, which sorts by its list, and its dialect refuses one there:

```php
$code = static fn (string $collation): Column => Column::create('code', DataType::VarChar)->length(20)->collation($collation);

$code('NOCASE')->toSql(new SqliteDialect());
// `code` VARCHAR(20) COLLATE `NOCASE` NULL
$code('en_US\.utf8')->toSql(new PostgresDialect());
// "code" VARCHAR(20) COLLATE "en_US.utf8" NULL
Table::alter('coupons')->modifyColumn($code('C'))->toSql(new PostgresDialect());
// ALTER TABLE "coupons" ALTER COLUMN "code" TYPE VARCHAR(20) COLLATE "C", ALTER COLUMN "code" DROP NOT NULL, ALTER COLUMN "code" DROP DEFAULT
```

### Generated columns — `generatedAs()`

`generatedAs()` makes a column hold an expression of the other columns of its row, which the engine computes and no statement writes. The column is `VIRTUAL`, computed when it is read, unless `stored: true` makes it `STORED`, computed when its row is written and kept:

```php
Table::create('people')
    ->column(Column::create('first_name', DataType::VarChar)->length(50))
    ->column(Column::create('last_name', DataType::VarChar)->length(50))
    ->column(Column::create('full_name', DataType::VarChar)->length(101)
        ->generatedAs(Expr::concat('first_name', Expr::val(' '), 'last_name'), stored: true));
// MariaDB:    CREATE TABLE `people` (`first_name` VARCHAR(50) NULL, `last_name` VARCHAR(50) NULL, `full_name` VARCHAR(101) GENERATED ALWAYS AS (CONCAT(`first_name`, ' ', `last_name`)) STORED)
// PostgreSQL: CREATE TABLE "people" ("first_name" VARCHAR(50) NULL, "last_name" VARCHAR(50) NULL, "full_name" VARCHAR(101) NULL GENERATED ALWAYS AS ((CAST("first_name" AS TEXT) || ' ' || "last_name")) STORED)
// SQLite:     CREATE TABLE `people` (`first_name` VARCHAR(50) NULL, `last_name` VARCHAR(50) NULL, `full_name` VARCHAR(101) NULL GENERATED ALWAYS AS ((`first_name` || ' ' || `last_name`)) STORED)

Column::create('email_lower', DataType::VarChar)->length(255)->generatedAs(Expr::func('LOWER', 'email'))->toSql(new PostgresDialect());
// "email_lower" VARCHAR(255) NULL GENERATED ALWAYS AS (LOWER("email")) VIRTUAL
```

The kind is written either way, in the one form all three engines take; MariaDB's `PERSISTENT` is its `STORED`.

- **On PostgreSQL a virtual column takes no index, no `UNIQUE` and no primary key**, so its dialect refuses one as a primary key; a stored column takes all three.
- **MariaDB and SQLite index a virtual column.** On MariaDB, which takes no expression as an index key, an index on a generated column is how an expression is indexed:

  ```php
  Table::alter('users')
      ->addColumn(Column::create('email_lower', DataType::VarChar)->length(255)->generatedAs(Expr::func('LOWER', 'email')))
      ->index(Index::create('ux_users_email_lower')->columns(['email_lower'])->unique())
      ->toSql(new MariaDbDialect());
  // ALTER TABLE `users` ADD COLUMN `email_lower` VARCHAR(255) GENERATED ALWAYS AS (LOWER(`email`)) VIRTUAL, ADD UNIQUE INDEX `ux_users_email_lower` (`email_lower`)
  ```

- **A generated column takes no default and no auto-increment** on any engine, and rendering it refuses either.
- **MariaDB takes neither `NULL` nor `NOT NULL` beside a generated column**, so its dialect writes neither and refuses `nullable(false)`: the column holds NULL wherever its expression gives one. PostgreSQL and SQLite enforce `NOT NULL` on one.
- **Neither MariaDB nor SQLite makes a generated column a primary key**, and their dialects refuse `primaryKey()` on one; `UNIQUE` on it is their way. A `PrimaryKey` constraint that names a generated column, or a virtual one on PostgreSQL, is the engine's to reject.
- **The expression is the engine's to check.** PostgreSQL takes an immutable one alone, so it rejects `NOW()`, and `CONCAT()` too, which is not immutable there; `Expr::concat()` renders as `||` on PostgreSQL, which is. SQLite rejects any function that is not deterministic, and MariaDB rejects one in a stored column and computes it in a virtual one when the column is read. PostgreSQL also rejects a generated column that reads another, which MariaDB and SQLite take.
- **No statement writes a generated column.** PostgreSQL and SQLite reject an `INSERT` or `UPDATE` that gives one a value, and so does MariaDB in its default strict mode. Outside it MariaDB ignores the value with a warning, and on a temporary table it ignores the value in strict mode too, without one.

`addColumn()` adds a generated column on every engine, and SQLite adds a stored one only to a table with no rows. `modifyColumn()` changes its expression, through `MODIFY COLUMN` on MariaDB and `SET EXPRESSION` on PostgreSQL:

```php
Table::alter('people')
    ->modifyColumn(Column::create('full_name', DataType::VarChar)->length(120)
        ->generatedAs(Expr::concat('last_name', Expr::val(', '), 'first_name'), stored: true))
    ->toSql(new PostgresDialect());
// ALTER TABLE "people" ALTER COLUMN "full_name" TYPE VARCHAR(120), ALTER COLUMN "full_name" DROP NOT NULL, ALTER COLUMN "full_name" SET EXPRESSION AS ((CAST("last_name" AS TEXT) || ', ' || "first_name"))
```

**PostgreSQL can fail to change a type and an expression in one `ALTER TABLE`**, so run such a change through `toStatements()`, which gives each one of its own, the type first. The two can be of one column, as here, or of two. In one statement, as `toSql()` renders them, PostgreSQL fails with an internal error, `cache lookup failed for index`, or for a constraint, where the column whose type changes has an index or a constraint, `NOT NULL` included. That is [a bug of PostgreSQL](https://www.postgresql.org/message-id/CACJufxHZsgn3zM5g-x7YmtFGzNDnRwR07S+GYfiUs+tZ45MDDw@mail.gmail.com), which 18 and 19 have:

```php
$total = static fn (DataType $type, int $times): Column => Column::create('total', $type)->generatedAs(Expr::mul('price', $times), stored: true);

Table::alter('orders')->modifyColumn($total(DataType::BigInt, 3), from: $total(DataType::Int, 2))->toStatements(new PostgresDialect());
// ['ALTER TABLE "orders" ALTER COLUMN "total" TYPE BIGINT',
//   'ALTER TABLE "orders" ALTER COLUMN "total" DROP NOT NULL, ALTER COLUMN "total" SET EXPRESSION AS (("price" * 3))']
```

Each of the two can write the whole table again. Without `from` a change always writes the type, so give it to a change of the expression alone, which is then one statement.

Given `from` with the same expression, the change leaves it out, as it does [a type that stays the same](#alter-table): PostgreSQL would write the whole table again for the expression of a stored column. So a stored column's type and its `NOT NULL` change by themselves:

```php
$fullName = static fn (int $length): Column => Column::create('full_name', DataType::VarChar)->length($length)
    ->generatedAs(Expr::concat('last_name', Expr::val(', '), 'first_name'), stored: true);

Table::alter('people')->modifyColumn($fullName(240), from: $fullName(120))->toSql(new PostgresDialect());
// ALTER TABLE "people" ALTER COLUMN "full_name" TYPE VARCHAR(240), ALTER COLUMN "full_name" DROP NOT NULL
```

**To change a column between written, stored and virtual, drop it and add it again.** MariaDB's `MODIFY COLUMN` makes a written column stored and a stored one written, and rejects any change to or from virtual. PostgreSQL's `ALTER COLUMN` makes none of these changes, and does not always say so: it runs `SET EXPRESSION` on a virtual column whose new definition is stored, and leaves it virtual. So its dialect refuses them, given `from`:

```php
$total = static fn (bool $stored): Column => Column::create('total', DataType::Int)->generatedAs(Expr::mul('price', 2), stored: $stored);

Table::alter('orders')->modifyColumn($total(true), from: $total(false))->toSql(new PostgresDialect());
// UnsupportedFeatureException: PostgreSQL cannot make total stored through ALTER COLUMN, as it was virtual; drop the column and add it again.

Table::alter('orders')->dropColumn($total(false))->addColumn($total(true))->toSql(new PostgresDialect());
// ALTER TABLE "orders" DROP COLUMN "total", ADD COLUMN "total" INT NULL GENERATED ALWAYS AS (("price" * 2)) STORED
```

The engine computes the values of a generated column again, and a written one comes back with none. PostgreSQL drops the column's indexes and constraints with it, so add them again too, and refuses the drop where a view uses the column. It makes a stored column written, with its values, through `DROP EXPRESSION`, which the builder has no form of: run it as [a statement of your own](statements.md#a-statement-of-your-own).

### Comments — `comment()`

`comment()` describes a table or a column with a text the engine keeps beside its definition, where a tool that reads the schema finds it. MariaDB takes it inside the definition, and the default dialect renders MariaDB's form. PostgreSQL takes it only in a `COMMENT ON` of its own, which `toStatements()` gives it after the table and before its indexes:

```php
$users = Table::create('users')
    ->column(Column::create('id', DataType::Int)->nullable(false))
    ->column(Column::create('status', DataType::VarChar)->length(20)->comment('pending, paid or void'))
    ->comment('Accounts that sign in');

echo $users;
// CREATE TABLE `users` (`id` INT NOT NULL, `status` VARCHAR(20) NULL COMMENT 'pending, paid or void') COMMENT 'Accounts that sign in'

$users->toStatements(new PostgresDialect());
// ['CREATE TABLE "users" ("id" INT NOT NULL, "status" VARCHAR(20) NULL)', 'COMMENT ON TABLE "users" IS \'Accounts that sign in\'',
//   'COMMENT ON COLUMN "users"."status" IS \'pending, paid or void\'']

$users->toSql(new PostgresDialect());
// UnsupportedFeatureException: PostgreSQL takes a comment only in a COMMENT ON of its own, which Table::toStatements() gives the comment of status.
```

The comment is quoted as any string is, its quotes and backslashes escaped as the dialect escapes them, and an empty one, `''`, is no comment on either engine. SQLite keeps no comment, and its dialect refuses one on a table and on a column.

**MariaDB keeps a comment only as long as its limits**, 1024 characters on a column and 2048 on a table, counted as characters rather than bytes. It rejects a longer one in its default strict mode and cuts it short outside it, so the MariaDB dialect refuses one. It keeps a comment in utf8mb3, which has no character beyond U+FFFF: over a utf8mb4 connection it writes `?` for one, such as an emoji, without a warning, on 12.3 as on 13.1. The dialect refuses that too, and PostgreSQL keeps either:

```php
Column::create('mood', DataType::VarChar)->length(8)->comment('one of 🙂 🙁')->toSql(new MariaDbDialect());
// UnsupportedFeatureException: MariaDB keeps a comment in utf8mb3, which has no character beyond U+FFFF, such as an emoji; drop it from the comment of mood.
```

**In `ALTER TABLE`, `comment()` changes the table's comment**, in its place among the operations, and `comment('')` removes it. Given `from`, the comment the table had, the change can be [reversed](migrations.md#undoing-an-alter-table). A column added or redefined with a comment carries it. On PostgreSQL each becomes a `COMMENT ON` after the `ALTER TABLE` that holds its operation, which goes on taking the operations after it, and one after `renameTo()` names the table as renamed. On MariaDB each stays in the `ALTER TABLE`, and the table is renamed [after it](#alter-table):

```php
$users = Table::alter('users')
    ->addColumn(Column::create('plan', DataType::VarChar)->length(10)->comment('free or paid'))
    ->renameTo('accounts')
    ->comment('');

$users->toStatements(new MariaDbDialect());
// ['ALTER TABLE `users` ADD COLUMN `plan` VARCHAR(10) NULL COMMENT \'free or paid\', COMMENT \'\'', 'ALTER TABLE `users` RENAME TO `accounts`']

$users->toStatements(new PostgresDialect());
// ['ALTER TABLE "users" ADD COLUMN "plan" VARCHAR(10) NULL', 'COMMENT ON COLUMN "users"."plan" IS \'free or paid\'',
//   'ALTER TABLE "users" RENAME TO "accounts"', 'COMMENT ON TABLE "accounts" IS \'\'']
```

**`modifyColumn()` treats a comment as each engine does.** MariaDB's `MODIFY COLUMN` redefines the column whole and drops a comment it does not restate. PostgreSQL keeps a comment apart from the definition, so a column redefined without one keeps its own there. Restate the comment to keep it on both engines, or give `comment('')` to remove it on both. Where `from`, the definition the column had, differs in its comment alone, PostgreSQL gets the `COMMENT ON` and no `ALTER TABLE`, which would let nothing read the table until its transaction ends:

```php
$plan = static fn (string $comment): Column => Column::create('plan', DataType::VarChar)->length(10)->comment($comment);

Table::alter('users')->modifyColumn($plan('free, team or paid'), from: $plan('free or paid'))->toStatements(new PostgresDialect());
// ['COMMENT ON COLUMN "users"."plan" IS \'free, team or paid\'']
```

### On PostgreSQL

The PostgreSQL dialect renders columns in PostgreSQL's own terms, since PostgreSQL rejects MySQL's:

| `DataType` | PostgreSQL |
|------------|------------|
| `TinyInt`, `Year` | `SMALLINT` |
| `MediumInt` | `INT` |
| `Float` | `REAL`, as a bare `FLOAT` there is double precision |
| `Double` | `DOUBLE PRECISION` |
| `TinyText`, `MediumText`, `LongText` | `TEXT` |
| `TinyBlob`, `Blob`, `MediumBlob`, `LongBlob` | `BYTEA` |
| `DateTime` | `TIMESTAMP` |

Every other type keeps its name. `->length(n)` and `->precision()` render only on `Char`, `VarChar`, `Decimal`, `Time`, `Timestamp`, `TimestampTz` and `DateTime`, where PostgreSQL takes a modifier, and are refused on any other type: PostgreSQL rejects `INT(11)` and `TEXT(10)`. `autoIncrement()` renders an identity column, `GENERATED BY DEFAULT AS IDENTITY`, which is `NOT NULL` whatever the column declares and takes no `DEFAULT`.

```php
Column::create('id', DataType::Int)->autoIncrement()->primaryKey()->toSql(new PostgresDialect());
// "id" INT NOT NULL GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY
```

### On SQLite

SQLite takes any type name, and reads from it how the column converts what it stores. The SQLite dialect keeps every type's name but three:

| Column | SQLite |
|--------|--------|
| an integer type with `autoIncrement()` | `INTEGER`, the one name `AUTOINCREMENT` goes with |
| `Json`, `Jsonb` | `TEXT`, as SQLite reads `JSON` and `JSONB` as numeric and would return the text `1.10` as the number 1.1 |
| `Uuid` | `TEXT`, for the same reason: a UUID of 32 decimal digits would come back as a float |

A length is part of the name and nothing more: `VARCHAR(255)` stores a longer string, and `DECIMAL(15,2)` stores `1.005` as the float it is rather than as an exact number.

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

**Every column that a `PrimaryKey` constraint names renders `NOT NULL` too**, whatever it declares. SQLite, alone among these engines, lets a primary key hold NULL unless the column says otherwise. **A default that is not a literal goes in parentheses**, the form SQLite takes for an expression; a literal renders bare. SQLite still refuses a default that is an expression in an `ADD COLUMN` on a table that has rows.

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

**`modifyColumn()` redefines a column by its name**, whole, as MariaDB's `MODIFY COLUMN` does, so what the new definition leaves out goes: a default, `NOT NULL`, or an [attribute](#attributes--unsigned-charset-collation-onupdatecurrenttimestamp) such as `UNSIGNED` or a collation. Given `from`, the definition the column had under the same name, the change holds what changing it back takes, so that [`reverse()`](migrations.md#undoing-an-alter-table) can undo it, as it does in a [`Schema::diff()`](schema-diff.md). A `from` under another name is refused.

In ALTER mode, `column()` adds a column as `addColumn()` does, `constraint()` adds a constraint, `index()` adds `ADD INDEX name (columns)`, which PostgreSQL and SQLite refuse for the same reason as in CREATE, and `comment()` changes the table's [comment](#comments--comment). An index's `ifNotExists()` writes `ADD INDEX IF NOT EXISTS`, which MariaDB takes. Calling ALTER-only methods (`addColumn`, `dropColumn`, `dropIndex`, `renameColumn`, `renameTo`, `modifyColumn`, `dropConstraint`, `validateConstraint`, `lock`, `algorithm`) on a `Table::create()` builder throws.

**`dropIndex()` drops an index among the operations**, by its name or given the `Index`, whose `ifExists()` writes `DROP INDEX IF EXISTS` and whose `concurrently()` ends the statement with `, LOCK=NONE` on MariaDB, as `index()`'s does. PostgreSQL and SQLite drop an index only in a `DROP INDEX` of its own, so their dialects refuse it in `toSql()`, and `toStatements()` gives it one. `dropColumn()` and `dropConstraint()` take the definition too, the `Column` or the constraint, and drop it by its name, so that [`reverse()`](migrations.md#undoing-an-alter-table) can add it back. On MariaDB a `PrimaryKey` given to `dropConstraint()` drops as `DROP PRIMARY KEY`, as MariaDB names every primary key `PRIMARY`, and a `ForeignKey` as `DROP FOREIGN KEY`, as its `DROP CONSTRAINT` keeps a foreign key in an `ALTER TABLE` that copies the table ([On each engine](migrations.md#on-each-engine)).

```php
$nick = Table::alter('users')->dropIndex(Index::drop('ix_nick')->ifExists())->dropColumn('nick');
// ALTER TABLE `users` DROP INDEX IF EXISTS `ix_nick`, DROP COLUMN `nick`

$nick->toStatements(new PostgresDialect());
// ['DROP INDEX IF EXISTS "ix_nick"', 'ALTER TABLE "users" DROP COLUMN "nick"']

Table::alter('users')->dropConstraint(PrimaryKey::create('pk_users')->columns(['id']));
// MariaDB: ALTER TABLE `users` DROP PRIMARY KEY
// PostgreSQL: ALTER TABLE "users" DROP CONSTRAINT "pk_users"

Table::alter('orders')->dropConstraint(ForeignKey::create('fk_orders_user')->columns(['user_id'])->references('users', ['id']));
// MariaDB: ALTER TABLE `orders` DROP FOREIGN KEY `fk_orders_user`
// PostgreSQL: ALTER TABLE "orders" DROP CONSTRAINT "fk_orders_user"
```

PostgreSQL has no `MODIFY COLUMN`, so there `modifyColumn()` becomes the three changes that redefine the same properties: the type, `NOT NULL` set or dropped, and the default set or dropped, as `MODIFY COLUMN` drops a default it does not restate. A [comment](#comments--comment) is not among them, as PostgreSQL keeps one apart from the definition.

```php
Table::alter('users')->modifyColumn(Column::create('email', DataType::VarChar)->length(320)->nullable(false))->toSql(new PostgresDialect());
// ALTER TABLE "users" ALTER COLUMN "email" TYPE VARCHAR(320), ALTER COLUMN "email" SET NOT NULL, ALTER COLUMN "email" DROP DEFAULT
```

**Given `from`, the change leaves out a type that stays the same.** So give it on PostgreSQL even to a change that nothing will reverse, as [`Schema::diff()`](schema-diff.md) gives it to each of its own:

```php
Table::alter('users')
    ->modifyColumn(
        Column::create('email', DataType::VarChar)->length(320)->default('none'),
        from: Column::create('email', DataType::VarChar)->length(320)->nullable(false)
    )
    ->toSql(new PostgresDialect());
// ALTER TABLE "users" ALTER COLUMN "email" DROP NOT NULL, ALTER COLUMN "email" SET DEFAULT 'none'
```

PostgreSQL takes a type for a change even where the column has it already. It refuses the statement where a view, a generated column, a trigger or a row security policy uses the column. Where none does, it puts the column's collation back to the type's own unless the definition names one, drops its statistics until the next `ANALYZE`, and builds its partial indexes again, and those on an expression. Two types are the same where the dialect writes them the same, as it does `TinyInt` and `SmallInt`. `NOT NULL` and the default are written whatever `from` says, so that the column ends as its new definition has it, and PostgreSQL reads no row for one that stays as it was.

A change PostgreSQL cannot cast automatically, such as `TEXT` to `INT`, needs a `USING` clause, which the builder renders for an [enumerated type](#a-column-that-becomes-of-a-type) alone. Making a column an identity or a primary key through `modifyColumn()` is refused there, as each is an operation of its own. So are ending an identity and changing a column [between written, stored and virtual](#generated-columns--generatedas), where `from` says what the column was. A column that is an identity, and was one by its `from`, stays one: the change leaves out the default, which PostgreSQL refuses to set or drop on an identity.

```php
Table::alter('users')
    ->modifyColumn(Column::create('id', DataType::BigInt)->autoIncrement(), from: Column::create('id', DataType::Int)->autoIncrement())
    ->toSql(new PostgresDialect());
// ALTER TABLE "users" ALTER COLUMN "id" TYPE BIGINT, ALTER COLUMN "id" SET NOT NULL
```

PostgreSQL also takes a rename only as the one operation of its `ALTER TABLE`, so its dialect refuses `renameColumn()` or `renameTo()` beside any other operation in `toSql()`. `renameTo()` takes a new name with no schema there, not even the table's own, as PostgreSQL renames a table inside its schema; a dot that is part of the name is [escaped](names.md). `ALTER TABLE ... SET SCHEMA`, which the builder has no form of, moves a table to another schema.

SQLite takes one operation per `ALTER TABLE`, of four kinds: `addColumn()`, `dropColumn()`, `renameColumn()` and `renameTo()`. Its dialect refuses `modifyColumn()`, `constraint()` and `dropConstraint()`, for which SQLite's way is to build a new table and copy the rows, `validateConstraint()`, and an added column that is a primary key. In `toSql()` it refuses a second operation and `index()` too. SQLite 3.54 adds and drops a `CHECK` constraint, which the dialect still refuses, as the versions before it reject one. `renameTo()` takes a name without a schema, as SQLite renames a table inside its own database.

**`toStatements()` splits an `ALTER TABLE` where the engine takes an operation only in a statement of its own**: an index on PostgreSQL and SQLite, which becomes a `CREATE INDEX`, or a `DROP INDEX` where `dropIndex()` drops it, a rename and a comment on PostgreSQL, the comment as a `COMMENT ON`, and every operation on SQLite. On PostgreSQL it also keeps the validations of constraints apart from the other operations, beside which they [hold the table's writes back](#adding-to-a-table-in-use--notvalid), and a change of type apart from one of a [generated column's expression](#generated-columns--generatedas), which PostgreSQL can fail to run in one. On MariaDB it starts a new statement at an operation MariaDB refuses beside one before it: a change to a column, or its drop, beside its rename; a `CHECK` added by the name of a foreign key given to `dropConstraint()`; and a foreign key added by the name of one that `dropConstraint()` drops by its name alone. Given the `ForeignKey` itself, MariaDB takes the two in one. The operations keep their order, but for a table's rename on MariaDB, which goes last, and the constraints added beside a type and an expression on PostgreSQL, which go with the expression, as they hold its values. `renameTo()` with a name that has no schema keeps the table in its own: PostgreSQL's schema, SQLite's database, or the [prefix](dialects.md#schema-simulation-mariadb) or database MariaDB's dialect writes for one. A statement after the rename names the table there:

```php
$users = Table::alter('users')
    ->addColumn(Column::create('nick', DataType::VarChar)->length(20))
    ->renameColumn('login', 'handle')
    ->index(Index::create('ix_nick')->columns(['nick']))
    ->renameTo('members');

$users->toStatements(new PostgresDialect());
// ['ALTER TABLE "users" ADD COLUMN "nick" VARCHAR(20) NULL', 'ALTER TABLE "users" RENAME COLUMN "login" TO "handle"',
//   'CREATE INDEX "ix_nick" ON "users" ("nick")', 'ALTER TABLE "users" RENAME TO "members"']
```

**On MariaDB, `renameTo()` runs last, in an `ALTER TABLE` of its own, or the table can lose its foreign keys.** Where one `ALTER TABLE` renames a table and copies it, as a change of a column's type, a dropped primary key or an added foreign key makes it do, MariaDB drops every foreign key the table had, without a word. A foreign key that references the table goes on naming it as it was, so every insert that gives a parent fails ([MDEV-25885](https://jira.mariadb.org/browse/MDEV-25885), open). Which operations copy the table depends on the table: on one with a unique key on a `TEXT` column, every operation does. So MariaDB's dialect refuses `renameTo()` beside any other operation in `toSql()`, and `toStatements()` runs it after them, which keeps every key on 12.3 and 13.1:

```php
$orders = Table::alter('orders')->renameTo('sales')->modifyColumn(Column::create('total', DataType::BigInt));

$orders->toStatements(new MariaDbDialect());
// ['ALTER TABLE `orders` MODIFY COLUMN `total` BIGINT NULL', 'ALTER TABLE `orders` RENAME TO `sales`']

$orders->toSql(new MariaDbDialect());
// UnsupportedFeatureException: MariaDB can lose a table's foreign keys to its rename beside another operation in one ALTER TABLE.
//   Table::toStatements() gives it an ALTER TABLE of its own.
```

The operations after `renameTo()` therefore run on the table by its old name, as they do in one `ALTER TABLE` on MariaDB. A foreign key on the table itself may reference it by either name: the statement writes the old one, and the key follows the rename. A `CHECK` that qualifies a column with the new name fails, as it does in one `ALTER TABLE`. Given [`AlterAlgorithm::Copy`](#changing-a-table-in-use--lock-and-algorithm), MariaDB loses the foreign keys even to a rename alone, so its dialect refuses the two together.

**One `ALTER TABLE` reads the table as it was before it**, on MariaDB as on PostgreSQL, but for MariaDB's indexes, which see the columns the statement adds and renames. The statements that PostgreSQL and SQLite run in turn each read the table as the one before left it. So an operation that names a column another one adds or renames, such as `addColumn()` of `b` followed by `renameColumn('b', 'c')`, fails on MariaDB, which reports *Unknown column 'b'*, and runs on the other two.

### Changing a table in use — `lock()` and `algorithm()`

**On MariaDB, an `ALTER TABLE` can hold back every write to its table until it ends, and nothing in its SQL says so.** Whether it does depends on the change and on the table. A change of a column's type copies the table, for one, and MariaDB takes writes to it meanwhile, unless the table has a foreign key whose action, on a delete or an update, is `CASCADE` or `SET NULL`. Under `lock(AlterLock::None)`, MariaDB refuses a change that it cannot make while the table is written, before it changes anything:

```php
Table::alter('posts')
    ->modifyColumn(Column::create('title', DataType::VarChar)->length(100))
    ->lock(AlterLock::None);
// ALTER TABLE `posts` MODIFY COLUMN `title` VARCHAR(100) NULL, LOCK=NONE
```

Where `title` is a `VARCHAR(50)` in `utf8mb4`, and `posts` has a foreign key that is `ON DELETE CASCADE`, MariaDB answers `1846 LOCK=NONE is not supported. Reason: ON DELETE CASCADE. Try LOCK=SHARED`. Without such a key it copies the table while it is written, and makes the change. Where `title` is in `latin1`, it needs no copy, and makes the change with the key too.

**`algorithm()` limits the work a change takes**, which a large table pays for even where its writes go on. MariaDB makes each change with the least work it can, and refuses the `ALTER TABLE` where one takes more than the limit:

| `AlterAlgorithm` | The most it allows | A change that takes it |
|------------------|--------------------|------------------------|
| `Instant` | a change to the table's definition alone | `addColumn()` |
| `NoCopy` | work inside the table that does not build it again | `index()` |
| `Inplace` | building the table again, inside the storage engine | `modifyColumn()` that makes a column `NOT NULL` |
| `Copy` | copying the table, which it makes MariaDB do for any change | `modifyColumn()` that changes a column's type |

```php
Table::alter('posts')
    ->addColumn(Column::create('views', DataType::Int))
    ->algorithm(AlterAlgorithm::Instant)
    ->lock(AlterLock::None);
// ALTER TABLE `posts` ADD COLUMN `views` INT NULL, ALGORITHM=INSTANT, LOCK=NONE
```

- **Of the locks, `None` alone is a limit.** Under `Shared` MariaDB holds the writes back, and under `Exclusive` the reads too, even for a change that needs neither. `Default`, on either method, is what MariaDB does without the clause, where the session leaves `alter_algorithm` alone.
- **No lock spares the wait for open transactions.** MariaDB waits for each one that has used the table, up to the session's `lock_wait_timeout`. Whatever comes to the table meanwhile, a read included, waits behind the `ALTER TABLE`.
- **Every statement carries both clauses, and MariaDB answers each statement by itself.** Where `toStatements()` splits the `ALTER TABLE`, a statement that MariaDB refuses leaves the ones before it made. A foreign key dropped by its name alone and added again by it goes in one statement and comes back in the next, so a limit that refuses the second leaves the table without the key. So does a foreign key that a `CHECK` of its name replaces.
- **`renameTo()` needs the table to itself.** MariaDB's dialect refuses it under `None` and `Shared`, before the changes ahead of the rename run. Rename the table in another `Table::alter()`, with no lock.
- **Under `Copy`, MariaDB gets two changes wrong without a word**, and its dialect refuses both. It loses the foreign keys of a table it renames ([MDEV-25885](https://jira.mariadb.org/browse/MDEV-25885)), and keeps one that `DROP CONSTRAINT` names ([MDEV-28904](https://jira.mariadb.org/browse/MDEV-28904)). Rename the table in another `Table::alter()`, without `Copy`, and give `dropConstraint()` the constraint itself.
- **An index [`concurrently()`](#building-without-blocking-writes--concurrently)** is `LOCK=NONE` too, which is written once. Beside any other lock it is refused.
- **`reverse()` keeps both clauses**, though undoing a change [can take more work](migrations.md#undoing-an-alter-table) than making it.
- **PostgreSQL and SQLite have neither clause**, and their dialects refuse both. A migration for more than one engine [asks the dialect](dialects.md#vendor-specific-feature-gates), as null names no lock and no algorithm:

```php
$dialect = new PostgresDialect();

Table::alter('posts')
    ->addColumn(Column::create('views', DataType::Int))
    ->lock($dialect->supports(Feature::AlterLockAlgorithm) ? AlterLock::None : null)
    ->toSql($dialect);
// ALTER TABLE "posts" ADD COLUMN "views" INT NULL
```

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

// PostgreSQL: NULLS [NOT] DISTINCT
UniqueKey::create('uq_users_email')->columns(['email'])->nullsNotDistinct();
// CONSTRAINT `uq_users_email` UNIQUE NULLS NOT DISTINCT (`email`)
```

`nullsDistinct()` / `nullsNotDistinct()` are accepted on the default dialect and on PostgreSQL, and rejected on MariaDB and on SQLite.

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

`ForeignKeyAction` cases: `CASCADE`, `RESTRICT`, `SET_NULL`, `SET_DEFAULT`, `NO_ACTION`. The MariaDB dialect refuses `SET_DEFAULT`, which MariaDB takes without an error and runs as `RESTRICT`. The SQLite dialect refuses a parent table named with a schema, as SQLite keeps a foreign key inside one database.

### Check

```php
Check::create('chk_users_age')->condition(Expr::binary('age', Binary::Ge, 0));
// CONSTRAINT `chk_users_age` CHECK ((`age` >= 0))

Check::create()->condition('LENGTH(email) > 5');
// CHECK (LENGTH(email) > 5)
```

Accepts a string (passed through verbatim, inside the `CHECK (...)`) or any `ExpressionInterface`.

### Adding to a table in use — `notValid()`

**An `ALTER TABLE` checks every row the table holds as it adds a foreign key or a `CHECK`.** Until it has, PostgreSQL holds back the writes to the table, and to the one a foreign key references, and for a `CHECK` the reads too. `notValid()` adds the constraint without that check, reading none of the rows. The constraint binds every row written from then on, and `validateConstraint()` checks the others later, while the table takes writes:

```php
$add = Table::alter('orders')
    ->constraint(ForeignKey::create('fk_orders_user')->columns(['user_id'])->references('users', ['id'])->notValid());

$add->toSql(new PostgresDialect());
// ALTER TABLE "orders" ADD CONSTRAINT "fk_orders_user" FOREIGN KEY ("user_id") REFERENCES "users" ("id") NOT VALID

$validate = Table::alter('orders')->validateConstraint('fk_orders_user');

$validate->toSql(new PostgresDialect());
// ALTER TABLE "orders" VALIDATE CONSTRAINT "fk_orders_user"
```

- **Run the two in two transactions.** A transaction keeps each lock it takes until it ends, so one that adds a constraint and validates it holds writes back while it reads every row, as adding it with the check does.
- **A validation shares its `ALTER TABLE` with other validations alone.** Beside any other operation, PostgreSQL reads the table under that one's lock, and the writes wait. So its dialect refuses `validateConstraint()` there in `toSql()`, and `toStatements()` gives the validations beside each other an `ALTER TABLE` of their own.
- **A row that breaks the constraint fails the validation**, which changes nothing: the constraint goes on binding what is written, and validates once the row is right. Until then, the rows the table held when it was added may break it.
- **Name the constraint**, as `validateConstraint()` takes a name.
- **`CREATE TABLE` ignores `notValid()`**, on every dialect, as a new table holds no row to check. So one definition creates the table, and adds the constraint in a [`Schema::diff()`](schema-diff.md) to a table that exists.
- **MariaDB and SQLite have neither statement**, and their dialects refuse both. A migration for more than one engine [asks the dialect](dialects.md#vendor-specific-feature-gates). MariaDB then adds the constraint with the check, and has nothing to validate later:

```php
$dialect = new MariaDbDialect();

Table::alter('orders')
    ->constraint(Check::create('ck_orders_total')->condition('total > 0')->notValid($dialect->supports(Feature::NotValidConstraint)))
    ->toSql($dialect);
// ALTER TABLE `orders` ADD CONSTRAINT `ck_orders_total` CHECK (total > 0)
```

**On PostgreSQL, a valid `CHECK` lets a column become `NOT NULL` with no row read.** `SET NOT NULL` reads the whole table under a lock that lets nothing else read it, unless a valid `CHECK` says already that the column `IS NOT NULL`. Add one in the two steps above, then give `modifyColumn()` the definition the column had, so that the change [leaves its type out](#alter-table):

```php
$email = static fn (): Column => Column::create('email', DataType::VarChar)->length(320);
$check = Check::create('ck_users_email')->condition(Expr::isNotNull('email'))->notValid();

Table::alter('users')->constraint($check)->toSql(new PostgresDialect());
// ALTER TABLE "users" ADD CONSTRAINT "ck_users_email" CHECK (("email" IS NOT NULL)) NOT VALID

Table::alter('users')->validateConstraint('ck_users_email')->toSql(new PostgresDialect());
// ALTER TABLE "users" VALIDATE CONSTRAINT "ck_users_email"

Table::alter('users')->modifyColumn($email()->nullable(false), from: $email())->toSql(new PostgresDialect());
// ALTER TABLE "users" ALTER COLUMN "email" SET NOT NULL, ALTER COLUMN "email" DROP DEFAULT

Table::alter('users')->dropConstraint($check)->toSql(new PostgresDialect());
// ALTER TABLE "users" DROP CONSTRAINT "ck_users_email"
```

Without `from`, the change writes the type too, and PostgreSQL reads every row to check the `CHECK` over it again. It also reads them where the `ALTER TABLE` that sets `NOT NULL` drops the `CHECK`, so drop it in a later one.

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

`orReplace()` and `ifNotExists()` are mutually exclusive. `temporary()` emits `CREATE TEMPORARY VIEW`, which the MariaDB dialect refuses, as MariaDB has no temporary views. The PostgreSQL dialect refuses `ifNotExists()` on a view, which PostgreSQL has no form of; `orReplace()` is the form it takes. The SQLite dialect refuses `orReplace()`, which SQLite has no form of, `withCheckOption()`, as a view there cannot be written through, and `cascade()` and `restrict()` on DROP VIEW.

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

The last two change with the dialect: MariaDB takes `NOCACHE` and `NOCYCLE`, and PostgreSQL takes `CACHE 1` in place of `NO CACHE`. On DROP, the MariaDB dialect refuses `cascade()` and `restrict()`, which MariaDB rejects on a sequence.

`nextVal()` returns a `NextValue` expression, suitable as a DEFAULT (`Column::sequence($seq)`) or in any other expression, which each dialect spells its own way: `` NEXT VALUE FOR `order_id_seq` `` on the default dialect and MariaDB, `nextval('"order_id_seq"')` on PostgreSQL, which has no `NEXT VALUE FOR`. The name is quoted when the expression renders, never bound.

SQLite has no sequences, and its dialect refuses every sequence statement and `nextVal()`. An `autoIncrement()` primary key is SQLite's form.

[↑ Back to top](#)

## Enumerated TYPE

PostgreSQL keeps a list of values as a type, with a name of its own and apart from any table. `EnumType` creates it, and `Column::enumType()` makes a column of it:

```php
$postgres = new PostgresDialect();
$values = ['new', 'paid', 'cancelled'];
$column = Column::create('status', DataType::Enum)->values($values)->enumType('order_status')->nullable(false)->default('new');

EnumType::create('order_status')->values($values)->toSql($postgres);
// CREATE TYPE "order_status" AS ENUM ('new', 'paid', 'cancelled')
Table::create('orders')->column($column)->toSql($postgres);
// CREATE TABLE "orders" ("status" "order_status" NOT NULL DEFAULT 'new')
```

**One definition of the column serves both engines**, and sorts by the order of the list on both. PostgreSQL's dialect writes the name of the type, which holds the values, and so does the default one. MariaDB's writes the [values](#enum-and-set--values), which each column holds there, and leaves the name out:

```php
Table::create('orders')->column($column)->toSql(new MariaDbDialect());
// CREATE TABLE `orders` (`status` ENUM('new', 'paid', 'cancelled') NOT NULL DEFAULT 'new')
```

**The type is created before a table that uses it**, and only where the engine has one, which `Dialect::supports()` tells. The dialects of MariaDB and SQLite refuse every statement of `EnumType`:

```php
$create = static fn (Dialect $dialect): array => [
    ...$dialect->supports(Feature::EnumTypes) ? EnumType::create('order_status')->values($values)->toStatements($dialect) : [],
    ...Table::create('orders')->column($column)->toStatements($dialect),
];

count($create($postgres));            // 2
count($create(new MariaDbDialect())); // 1
```

The name of a type is read as a table's is: `app.order_status` is in the schema `app`, and a dot that is part of the name is [escaped](names.md).

### Changing a type

```php
EnumType::alter('order_status')->addValue('sent', after: 'paid')->toSql($postgres);
// ALTER TYPE "order_status" ADD VALUE 'sent' AFTER 'paid'
EnumType::alter('order_status')->renameValue('cancelled', 'void')->toSql($postgres);
// ALTER TYPE "order_status" RENAME VALUE 'cancelled' TO 'void'
EnumType::alter('order_status')->renameTo('status')->toSql($postgres);
// ALTER TYPE "order_status" RENAME TO "status"
EnumType::drop('status')->ifExists()->toSql($postgres);
// DROP TYPE IF EXISTS "status"
```

`addValue()` puts the value last, or beside one the type has, with `before` or `after`. `ifNotExists: true` leaves a type that has the value as it is. A value renamed is renamed in every row that holds it, and the columns of a type that is renamed follow it. PostgreSQL makes one change in an `ALTER TYPE`, so a second one on the same builder is refused. Three things are PostgreSQL's own:

- **No statement can use a value in the transaction that adds it**, unless the type was created there too. So the row that holds a new value is written after that transaction.
- **No statement takes a value out of a type, or moves one.** A second type does, which each column changes to:

  ```php
  $of = static fn (string $type): Column => Column::create('status', DataType::Enum)->enumType($type)->nullable(false);
  $statements = [
      EnumType::alter('order_status')->renameTo('order_status_old'),
      EnumType::create('order_status')->values(['paid', 'new']),
      Table::alter('orders')->modifyColumn($of('order_status'), from: $of('order_status_old')),
      EnumType::drop('order_status_old'),
  ];

  array_map(static fn (Statement $statement): string => $statement->toStatements($postgres)[0], $statements);
  // ['ALTER TYPE "order_status" RENAME TO "order_status_old"', 'CREATE TYPE "order_status" AS ENUM (\'paid\', \'new\')',
  //   'ALTER TABLE "orders" ALTER COLUMN "status" TYPE "order_status" USING CAST(CAST("status" AS TEXT) AS "order_status"), ALTER COLUMN "status" SET NOT NULL, ALTER COLUMN "status" DROP DEFAULT',
  //   'DROP TYPE "order_status_old"']
  ```

  The change fails while a row holds a value the new type lacks. It fails too where a `CHECK`, or an index with a condition, compares the column with a value, which is of the old type there. Drop either first, and add it again after.
- **It drops no type that a column is of.** `cascade()` drops every such column with the type, and what each one holds.

### A column that becomes of a type

PostgreSQL casts no value to an enumerated type by itself, so `modifyColumn()` writes the `USING` that does. It does not cast the default either, so the old one is dropped first, and the change sets the new one:

```php
Table::alter('orders')
    ->modifyColumn(
        Column::create('status', DataType::Enum)->enumType('order_status')->nullable(false)->default('new'),
        from: Column::create('status', DataType::VarChar)->length(10)->default('new')
    )
    ->toSql($postgres);
// ALTER TABLE "orders" ALTER COLUMN "status" DROP DEFAULT,
//   ALTER COLUMN "status" TYPE "order_status" USING CAST(CAST("status" AS TEXT) AS "order_status"),
//   ALTER COLUMN "status" SET NOT NULL, ALTER COLUMN "status" SET DEFAULT 'new'
```

Without `from` the cast leaves out the `TEXT` between the two, so that a column which is of the type already is not written again. It then takes a `VARCHAR` or a `TEXT`, and neither a `CHAR` nor another enumerated type.

**The column holds no text on PostgreSQL**, so `like()`, `contains()` and the functions of a text take it as `Expr::cast('status', CastType::Text)`, which runs on MariaDB too.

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

Index::create('idx_users_email')
    ->table('users')
    ->columns(['email'])
    ->ifNotExists();
// CREATE INDEX IF NOT EXISTS `idx_users_email` ON `users` (`email`)

Index::drop('idx_users_email')->ifExists()->cascade();
// DROP INDEX IF EXISTS `idx_users_email` CASCADE
```

**`IF NOT EXISTS` looks at the name alone**, so an index of the name on other columns stays as it is. On PostgreSQL and SQLite an index's name is unique in its schema, so an index of the name on another table is reason enough to create none. MariaDB looks only at the index's own table.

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

**PostgreSQL** keeps an index in its table's schema. It takes the schema on the table in CREATE INDEX, where the index's name cannot carry one, and before the index's name in DROP INDEX, which names no table. Dropped by its name alone, an index is looked for along the search path, where an index of the same name in another schema can come first. So the PostgreSQL dialect writes the table's schema before the index's name on DROP:

```php
Index::create('ix_kind')->table('rep.events')->columns(['kind'])->toSql(new PostgresDialect());
// CREATE INDEX "ix_kind" ON "rep"."events" ("kind")

Index::drop('ix_kind')->table('rep.events')->toSql(new PostgresDialect());
// DROP INDEX "rep"."ix_kind"
```

### Keys

`columns()` takes each key as a column's name, an expression, or an `Order` over either, which gives the key its direction and where its NULLs sort:

```php
Index::create('ix_posts_feed')
    ->table('posts')
    ->columns(['author_id', new Order('created_at', Direction::DESC)]);
// CREATE INDEX `ix_posts_feed` ON `posts` (`author_id`, `created_at` DESC)

Index::create('ix_users_email_lower')
    ->table('users')
    ->columns([Expr::func('LOWER', 'email')])
    ->toSql(new PostgresDialect());
// CREATE INDEX "ix_users_email_lower" ON "users" ((LOWER("email")))
```

**A string is a column's name, whole**: `'created_at DESC'` names a column of that name, and the direction goes in an `Order`. **An expression renders in parentheses**, which PostgreSQL requires around one that is not a function call and the other engines take; a column, from `Expr::ref()` or `Expr::col()`, renders bare. A key sorted as a query sorts lets the index serve its `ORDER BY`, which is what [keyset pagination](select.md#keyset-pagination--seekafter) reads.

- **MariaDB** takes neither an expression nor a NULLs placement as a key, and its dialect refuses both; an index on a [generated column](#generated-columns--generatedas) is how MariaDB indexes an expression.
- **SQLite** rejects `NULLS FIRST` and `NULLS LAST` on a key, and its dialect refuses them.

### Partial indexes — `where()`

`where()` indexes only the rows that match its condition. A second call adds its condition with AND, as `Select::where()` does, and the values render inline, as in every DDL statement:

```php
Index::create('ux_users_email_live')
    ->table('users')
    ->columns(['email'])
    ->unique()
    ->where(Expr::isNull('deleted_at'));
// CREATE UNIQUE INDEX `ux_users_email_live` ON `users` (`email`) WHERE (`deleted_at` IS NULL)
```

A unique partial index keeps the email unique among the rows it holds, so a deleted user's email can be taken again. MariaDB has no partial index, and its dialect refuses one.

### Methods and `INCLUDE`

`using()` names the structure the index is built as, an `IndexMethod`: `BTree`, `Hash`, `Gist`, `SpGist`, `Gin` or `Brin`. `include()` stores columns in the index beside its keys, without sorting on them, so a query that reads only them and the keys can read the index alone:

```php
Index::create('ix_docs_tags')->table('docs')->columns(['tags'])->using(IndexMethod::Gin)->toSql(new PostgresDialect());
// CREATE INDEX "ix_docs_tags" ON "docs" USING GIN ("tags")

Index::create('ix_orders_customer')->table('orders')->columns(['customer_id'])->include(['total'])->toSql(new PostgresDialect());
// CREATE INDEX "ix_orders_customer" ON "orders" ("customer_id") INCLUDE ("total")
```

- **PostgreSQL** builds each method, and says itself which of them a key, uniqueness or `INCLUDE` suits: only a B-tree is unique or sorts its keys, and a hash index takes one key and no `INCLUDE`. The dialect leaves that to PostgreSQL's error, as it leaves whether a method has an operator class for the column's type.
- **MariaDB** writes the method after the keys, and builds an index as a B-tree alone: InnoDB builds one `USING HASH` as a B-tree, or as a hash in a hidden column when it is unique. So its dialect refuses every method but `BTree`; a MEMORY table's index is a hash without `using()`.
- **SQLite** builds every index as a B-tree and takes no `USING`, so its dialect writes nothing for `BTree` and refuses the rest.
- **Neither MariaDB nor SQLite has `INCLUDE`**, and their dialects refuse it; adding the columns to the keys is their way.

### Building without blocking writes — `concurrently()`

`concurrently()` builds or drops the index while the table takes writes:

```php
Index::create('ix_orders_placed')->table('orders')->columns(['placed_at'])->concurrently();
// PostgreSQL: CREATE INDEX CONCURRENTLY "ix_orders_placed" ON "orders" ("placed_at")
// MariaDB:    CREATE INDEX `ix_orders_placed` ON `orders` (`placed_at`) LOCK=NONE

Index::drop('ix_orders_placed')->table('orders')->concurrently();
// PostgreSQL: DROP INDEX CONCURRENTLY "ix_orders_placed"
// MariaDB:    ALTER TABLE `orders` DROP INDEX `ix_orders_placed`, LOCK=NONE
```

- **PostgreSQL** builds an index concurrently only outside a transaction, and drops one that way only without `CASCADE`, which its dialect refuses.
- **MariaDB's `LOCK=NONE`** makes the change while the table takes writes, or fails rather than lock it. `DROP INDEX` rejects `LOCK=NONE`, so a concurrent drop is an `ALTER TABLE`. An `ALTER TABLE` that adds an index concurrently ends with `, LOCK=NONE`, which holds for every change in it, as [`lock()`](#changing-a-table-in-use--lock-and-algorithm) writes it for an `ALTER TABLE` with no index.
- **SQLite** builds and drops an index while it holds the write lock of the database, and its dialect refuses `concurrently()`.

**Inside `CREATE TABLE`, `concurrently()` writes nothing**, and nor does it in the `CREATE INDEX` that `toStatements()` gives an index after its new table: an index is as new as its table there, and PostgreSQL refuses `CONCURRENTLY` inside the transaction such statements often run in. After `Table::alter()`, the table is in use, and the index keeps it.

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

MariaDB has no schema namespace independent of the database, so the `MariaDbDialect` rejects `CREATE/DROP/ALTER SCHEMA` with `UnsupportedFeatureException`. **Table references** through a `schema.table` identifier are silently flattened to `schema_table` on MariaDB, or name a table of the database `schema` with `SchemaNames::Database` — see [Dialects — Schema simulation](dialects.md#schema-simulation-mariadb).

SQLite's schema is a database attached with `ATTACH DATABASE`, so the `SqliteDialect` rejects schema DDL as well, and passes a `schema.table` name through — see [Dialects — Attached databases](dialects.md#attached-databases-sqlite).

[↑ Back to top](#)

## GRANT and REVOKE

```php
$grant = Grant::create(Privilege::Select)->on('orders')->to('reports');
// GRANT SELECT ON `orders` TO `reports`

Revoke::create(Privilege::Select, Privilege::Insert)->on('orders')->from('reports');
// REVOKE SELECT, INSERT ON `orders` FROM `reports`

Grant::create(Privilege::Select, Privilege::Update)->on('orders')->columns(['id', 'total'])->to('reports');
// GRANT SELECT (`id`, `total`), UPDATE (`id`, `total`) ON `orders` TO `reports`
```

`to()` and `from()` add a user at each call, a role as well. A user's name is one identifier, so a dot in it needs no escape. On MariaDB an account has a host too, the second argument, and is any host's without one:

```php
Grant::create(Privilege::Select)->on('orders')->to('ana.silva')->to('app', 'localhost')->toSql(new MariaDbDialect());
// GRANT SELECT ON `orders` TO `ana.silva`, `app`@`localhost`
```

`Grant` and `Revoke` are both a `PrivilegeStatement`, which holds what the privileges are on as a `PrivilegeTarget`:

| Method | The privileges are on | MariaDB | PostgreSQL |
|--------|-----------------------|---------|------------|
| `on('orders')` | a table or a view, and with `columns()` some of its columns | ✅ | ✅ |
| `onAllTables('app')` | every table and view of a schema | with `SchemaNames::Database` | the ones there are as it runs |
| `onFutureTables('app')` | the tables and views created later | ❌, `onAllTables()` covers them | ✅ |
| `onSequence('order_numbers')` | a sequence | ❌, `on()` names it | ✅ |
| `onAllSequences('app')` | every sequence of a schema | ❌, `onAllTables()` covers them | the ones there are as it runs |
| `onFutureSequences('app')` | the sequences created later | ❌, `onAllTables()` covers them | ✅ |
| `onSchema('app')` | the schema itself: `Usage`, `Create` | ❌, none is needed | ✅ |

Access to a whole schema is one statement on MariaDB and three on PostgreSQL:

```php
$database = new MariaDbDialect(schemas: SchemaNames::Database);
$postgres = new PostgresDialect();

Grant::create(Privilege::Select)->onAllTables('my_app')->to('reports')->toSql($database); // GRANT SELECT ON `my\_app`.* TO `reports`

Grant::create(Privilege::Usage)->onSchema('my_app')->to('reports')->toSql($postgres);        // GRANT USAGE ON SCHEMA "my_app" TO "reports"
Grant::create(Privilege::Select)->onAllTables('my_app')->to('reports')->toSql($postgres);    // GRANT SELECT ON ALL TABLES IN SCHEMA "my_app" TO "reports"
Grant::create(Privilege::Select)->onFutureTables('my_app')->to('reports')->toSql($postgres); // ALTER DEFAULT PRIVILEGES IN SCHEMA "my_app" GRANT SELECT ON TABLES TO "reports"
```

**MariaDB reads the database's name as a pattern there**, in which `_` is any character and `%` any text: a grant on `my_app` unescaped opens a database called `myXapp` too. The dialect escapes the name. A `REVOKE` has to name the pattern as it was granted, so one built here does not find a grant written by hand without the escape, and MariaDB answers with error 1141. `on()` refuses a `*`, which would reach every table by an unescaped name.

**PostgreSQL's future tables are the ones one user creates**: the one who runs the statement, or the one named in the second argument, `onFutureTables('my_app', 'deploy')`. A table that another user creates is not covered.

The privileges each engine has:

| `Privilege` | On |
|-------------|----|
| `Select`, `Update` | a table, or its columns, and on PostgreSQL a sequence |
| `Insert`, `References` | a table, or its columns |
| `Delete`, `Trigger` | a table |
| `All`, given alone | a table or a schema, and on PostgreSQL columns or a sequence |
| `Truncate` | a table, on PostgreSQL |
| `Usage` | a schema or a sequence, on PostgreSQL |
| `Create` | a table on MariaDB, and a schema on PostgreSQL |
| `Alter`, `Drop`, `Index`, `CreateView`, `ShowView` | a table, on MariaDB |

**A `REVOKE` that takes nothing may say so or not.** MariaDB answers with an error where the user has no privilege at all on what it names, and PostgreSQL succeeds. On PostgreSQL that includes a `REVOKE` on a column from a user who has the privilege on the whole table, who reads the column still: revoke it on the table, and grant it on the columns left.

**The user is there already.** The builder creates none. MariaDB refuses one it does not know with error 1133, but with `NO_AUTO_CREATE_USER` taken out of its `sql_mode`, where it is by default, it creates that user with no password. MariaDB commits a transaction when it runs a grant, and PostgreSQL rolls the grant back with one.

A grant [reverses](migrations.md) to the revoke of the same privileges, and a revoke is not reversed:

```php
$grant->reverse(); // REVOKE SELECT ON `orders` FROM `reports`
```

### Privileges on a sequence — `onSequence()`

A user needs a privilege on a [sequence](#sequence) to take its next value, and so to insert into a table where a column takes it by default, from `Column::sequence()`. Each engine has its own for that:

```php
Grant::create(Privilege::Usage)->onSequence('order_numbers')->to('app')->toSql($postgres);
// GRANT USAGE ON SEQUENCE "order_numbers" TO "app"

Grant::create(Privilege::Select, Privilege::Insert)->on('order_numbers')->to('app')->toSql($database);
// GRANT SELECT, INSERT ON `order_numbers` TO `app`
```

- **On PostgreSQL** `Usage` takes the next value, `Update` takes it and sets it, and `Select` reads the last one. `onAllSequences()` and `onFutureSequences()` cover the sequences of a schema, as the two methods for its tables do.
- **MariaDB grants on a sequence as on a table**, so `on()` names it, and its dialect refuses `onSequence()`. `Select` and `Insert` together take the next value, and let the user set it as well. A grant from `onAllTables()` covers the sequences of the database too. Behind a column's default, MariaDB asks for both, even of an `INSERT` that gives the column a value.

A column with `autoIncrement()` needs none of this, on either engine.

### Passing privileges on — `withGrantOption()`

`withGrantOption()` lets the users of a grant give others the privileges they get:

```php
$lead = Grant::create(Privilege::Select)->on('orders')->to('lead')->withGrantOption();
// GRANT SELECT ON `orders` TO `lead` WITH GRANT OPTION
```

What that opens, and what closes it, differs between the engines:

| | MariaDB | PostgreSQL |
|---|---------|------------|
| What the user can pass on | every privilege they hold on the table, whichever grant gave it, or on the database with `onAllTables()` | the privileges of this grant |
| A `REVOKE` of the privileges | leaves the option, and the user can pass on what they are given there later | takes the option too |
| What the user passed on | stays with whoever got it | makes the `REVOKE` fail, unless it has `cascade()` |

**The reverse of the grant takes the option too**, and so does a `Revoke` with `withGrantOption()`:

```php
$lead->reverse()->toSql($database);            // REVOKE SELECT, GRANT OPTION ON `orders` FROM `lead`
$lead->reverse()->toSql($postgres);            // REVOKE SELECT ON "orders" FROM "lead"
$lead->reverse()->cascade()->toSql($postgres); // REVOKE SELECT ON "orders" FROM "lead" CASCADE
```

`cascade()` takes the privilege from everyone it was passed on to. MariaDB has no such form, and its dialect refuses it: revoke the privilege from each of them.

**`grantOptionOnly()` takes the option and leaves the privileges:**

```php
$only = Revoke::create(Privilege::All)->on('orders')->from('lead')->grantOptionOnly();

$only->toSql($database); // REVOKE GRANT OPTION ON `orders` FROM `lead`
$only->toSql($postgres); // REVOKE GRANT OPTION FOR ALL PRIVILEGES ON "orders" FROM "lead"
```

PostgreSQL takes the option of one privilege as well, such as `Privilege::Select`. MariaDB has one option for the whole table, so its dialect takes it with `Privilege::All` and refuses any other.

**MariaDB takes every privilege and the option in two statements**, which `toStatements()` gives and `toSql()` refuses to write as one:

```php
Grant::create(Privilege::All)->on('orders')->to('lead')->withGrantOption()->reverse()->toStatements($database);
// ['REVOKE GRANT OPTION ON `orders` FROM `lead`', 'REVOKE ALL PRIVILEGES ON `orders` FROM `lead`']
```

**On PostgreSQL, revoke a privilege from the user who passed it on.** The owner's `REVOKE` takes what the owner gave, so one from a user who got the privilege from `lead` succeeds and takes nothing.

[↑ Back to top](#)
