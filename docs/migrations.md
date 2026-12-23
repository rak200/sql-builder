[← Docs index](README.md)

# Migrations — `reverse()` and `Migration`

**Every DDL builder is `Reversible`: `reverse()` gives the statement that undoes it**, built from
what the builder holds. A `CREATE` undoes to the `DROP` of what it creates, and an `ALTER TABLE` to
the `ALTER TABLE` that undoes each of its operations, the last first. What a builder holds no
definition of, such as the table a `DROP TABLE` drops, it cannot bring back, and `reverse()` refuses
it with an `IrreversibleException`. A [`Migration`](#migration) is written once, as the statements
of `up()`, and derives `down()` from them.

```php
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Migration;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
```

## Contents

- [What reverses to what](#what-reverses-to-what)
- [Undoing an ALTER TABLE](#undoing-an-alter-table)
- [What cannot be reversed](#what-cannot-be-reversed)
- [Migration](#migration)
- [Running a migration](#running-a-migration)
- [On each engine](#on-each-engine)

[↑ Back to top](#)

## What reverses to what

| Statement | Its reverse |
|-----------|-------------|
| `Table::create()` | `Table::drop()` |
| `Table::alter()` | the `Table::alter()` that [undoes each operation](#undoing-an-alter-table) |
| `Index::create()` | `Index::drop()` on the same table, `concurrently()` if the create has it |
| `View::create()` | `View::drop()` |
| `Sequence::create()` | `Sequence::drop()` |
| `Schema::create()` | `Schema::drop()` |
| `Schema::alter()` with `renameTo()` | the rename back |

**A guard turns around**: `ifNotExists()` on a create becomes `ifExists()` on its drop, so a
statement that may have created nothing has a reverse that may drop nothing. A table's drop takes
its indexes, its constraints and its comments with it, so the reverse of a `CREATE TABLE` is one
statement, whatever the table holds:

```php
Table::create('orders')
    ->ifNotExists()
    ->column(Column::create('id', DataType::Int)->nullable(false)->primaryKey())
    ->column(Column::create('user_id', DataType::Int))
    ->index(Index::create('ix_orders_user')->columns(['user_id']))
    ->reverse();
// DROP TABLE IF EXISTS `orders`

Index::create('ix_orders_user')->table('orders')->columns(['user_id'])->concurrently()->reverse();
// PostgreSQL: DROP INDEX CONCURRENTLY "ix_orders_user"
// MariaDB: ALTER TABLE `orders` DROP INDEX `ix_orders_user`, LOCK=NONE
```

`reverse()` returns a new builder, and leaves the one it reverses as it was.

[↑ Back to top](#)

## Undoing an ALTER TABLE

**Each operation undoes to its opposite, the last first**, on the table by the name the
`ALTER TABLE` leaves it with:

| Operation | Undone by |
|-----------|-----------|
| `addColumn()` | `dropColumn()` of the column |
| `dropColumn()`, given the `Column` | `addColumn()` of it |
| `index()` | `dropIndex()` of the index |
| `dropIndex()`, given an index from `Index::create()` | `index()` of it |
| `constraint()`, of a named constraint | `dropConstraint()` of it |
| `dropConstraint()`, given the constraint | `constraint()` of it |
| `renameColumn('a', 'b')` | `renameColumn('b', 'a')` |
| `renameTo()` | `renameTo()` the name the table had |
| `modifyColumn($column, from: $was)` | `modifyColumn($was, from: $column)` |
| `comment($comment, from: $was)` | `comment($was, from: $comment)` |

```php
$alter = Table::alter('users')
    ->addColumn(Column::create('plan', DataType::VarChar)->length(10))
    ->index(Index::create('ix_plan')->columns(['plan']))
    ->dropColumn(Column::create('legacy', DataType::Int))
    ->renameTo('accounts');

$alter->reverse();
// ALTER TABLE `accounts` RENAME TO `users`, ADD COLUMN `legacy` INT NULL, DROP INDEX `ix_plan`, DROP COLUMN `plan`

$alter->reverse()->toStatements(new PostgresDialect());
// ['ALTER TABLE "accounts" RENAME TO "users"', 'ALTER TABLE "users" ADD COLUMN "legacy" INT NULL', 'DROP INDEX "ix_plan"',
//   'ALTER TABLE "users" DROP COLUMN "plan"']
```

**A change is undone only where it holds what it changes.** `modifyColumn()` and `comment()`
take what they change as it will be, which is all running them needs. Given `from`, the column under
the same name or the comment as they were, they also hold what changing them back needs.
[`Schema::diff()`](schema-diff.md) gives every change it makes its `from`:

```php
Table::alter('users')
    ->modifyColumn(Column::create('email', DataType::VarChar)->length(320), from: Column::create('email', DataType::VarChar)->length(255))
    ->comment('Accounts that sign in', from: '')
    ->reverse();
// ALTER TABLE `users` COMMENT '', MODIFY COLUMN `email` VARCHAR(255) NULL
```

**A drop is undone only where it holds what it drops.** `dropColumn()`, `dropIndex()` and
`dropConstraint()` take a name, which is all a drop needs, or the definition, which is what adding
it back needs. Given the definition, each drops by its name, so the statement is the same either
way:

```php
Table::alter('users')->dropColumn(Column::create('legacy', DataType::Int));
// ALTER TABLE `users` DROP COLUMN `legacy`
```

**A reverse adds back what the statement holds, not what the engine changed beside it.** An index
on a column that a drop removes goes with the column on MariaDB and PostgreSQL, and SQLite refuses
the drop while one is there; [each engine](#on-each-engine) differs in the detail. So a statement
that drops an indexed column drops the index first, given its definition, and its reverse creates
the index again once the column is back:

```php
Table::alter('users')
    ->dropIndex(Index::create('ix_legacy')->columns(['legacy']))
    ->dropColumn(Column::create('legacy', DataType::Int))
    ->reverse();
// ALTER TABLE `users` ADD COLUMN `legacy` INT NULL, ADD INDEX `ix_legacy` (`legacy`)
```

[↑ Back to top](#)

## What cannot be reversed

**`reverse()` refuses, with an `IrreversibleException`, a statement that does not hold what undoing
it takes**:

- a `DROP` of a table, an index, a view, a sequence or a schema, which holds no definition of what
  it drops, and `TRUNCATE TABLE`, which holds none of the rows it removes;
- `CREATE OR REPLACE VIEW`, which may replace a view it holds no definition of;
- `ALTER SEQUENCE`, which holds what it changes as it will be, not as it was, and so do
  `modifyColumn()` and `comment()` in an `ALTER TABLE`, unless given what they change as `from`;
- a drop given a name rather than a definition, and an index given to `dropIndex()` from
  `Index::drop()`;
- a constraint added with no name, or as an expression, which no `DROP CONSTRAINT` can name.

```php
Table::alter('users')->modifyColumn(Column::create('email', DataType::VarChar)->length(320))->reverse();
// IrreversibleException: modifyColumn() holds email as it will be, not as it was, so it cannot be reversed;
//   give it the Column it was, as from.
```

The refusal depends on the statement alone, never on a dialect, so `reverse()` throws before
anything renders. A statement that cannot be reversed still runs forward, and a migration that holds
one writes its `down()` by hand.

[↑ Back to top](#)

## Migration

**A `Migration` gives `up()`, and `down()` reverses each of its statements, the last first**, so
that what was created last, and may depend on what came before it, goes first. `upStatements()` and
`downStatements()` render either for a dialect, one string per statement, in the order they run. A
table renders through `toStatements()`, as an engine may take it in more than one.

```php
final class CreateOrders extends Migration
{
    public function up(): array
    {
        return [
            Table::create('orders')
                ->column(Column::create('id', DataType::Int)->nullable(false)->primaryKey())
                ->column(Column::create('user_id', DataType::Int)->nullable(false))
                ->comment('One row per order'),
            Index::create('ix_orders_user')->table('orders')->columns(['user_id']),
        ];
    }
}

(new CreateOrders())->upStatements(new PostgresDialect());
// ['CREATE TABLE "orders" ("id" INT NOT NULL PRIMARY KEY, "user_id" INT NOT NULL)', 'COMMENT ON TABLE "orders" IS \'One row per order\'',
//   'CREATE INDEX "ix_orders_user" ON "orders" ("user_id")']

(new CreateOrders())->downStatements(new PostgresDialect());
// ['DROP INDEX "ix_orders_user"', 'DROP TABLE "orders"']
```

A migration whose `up()` returns a [`Schema::diff()`](schema-diff.md#in-a-migration) derives its
`down()` the same way, as a diff holds what undoing each of its operations takes. A migration whose
`up()` holds a statement that cannot be reversed overrides `down()`:

```php
final class DropSessions extends Migration
{
    public function up(): array
    {
        return [Table::drop('sessions')];
    }

    public function down(): array
    {
        return [Table::create('sessions')->column(Column::create('token', DataType::VarChar)->length(64))];
    }
}

(new DropSessions())->downStatements(new MariaDbDialect());
// ['CREATE TABLE `sessions` (`token` VARCHAR(64) NULL)']
```

[↑ Back to top](#)

## Running a migration

**The library renders a migration, and stops there**: running its statements, and recording which
migrations ran, is left to the application, as running any statement is.

**A transaction undoes a failed migration on PostgreSQL and SQLite, and not on MariaDB.** PostgreSQL
and SQLite roll DDL back, so a migration run in one transaction leaves nothing behind when one of
its statements fails. MariaDB commits each DDL statement as it runs it, so a statement that fails
there leaves the ones before it applied, and `ROLLBACK` takes none of them back. PostgreSQL refuses
`CONCURRENTLY` inside a transaction, on `CREATE INDEX` and `DROP INDEX` alike, so a migration that
builds or drops an index concurrently runs outside one there.

[↑ Back to top](#)

## On each engine

**MariaDB names every primary key `PRIMARY`**, whatever name it is given, so a `PrimaryKey` given to
`dropConstraint()` drops as `DROP PRIMARY KEY`, and so does the reverse of one added. A primary key
dropped by its name is not found there.

```php
Table::alter('orders')->constraint(PrimaryKey::create('pk_orders')->columns(['id']))->reverse();
// MariaDB: ALTER TABLE `orders` DROP PRIMARY KEY
// PostgreSQL: ALTER TABLE "orders" DROP CONSTRAINT "pk_orders"
```

**MariaDB drops a foreign key with `DROP FOREIGN KEY`**, given the `ForeignKey` or reversing one
added, because its `DROP CONSTRAINT` keeps a foreign key, still enforced and without a word, in an
`ALTER TABLE` that copies the table, as dropping the primary key, changing a column's type or
adding a foreign key does ([MDEV-28904](https://jira.mariadb.org/browse/MDEV-28904) and
[MDEV-32270](https://jira.mariadb.org/browse/MDEV-32270), open). A foreign key dropped by its name
alone keeps `DROP CONSTRAINT`, as nothing says what kind of constraint the name is.

**MariaDB renames a table last, up and down.** In one `ALTER TABLE` with other operations the rename
can lose the table's foreign keys, so `toStatements()` gives it one of its own, after the others
([DDL](ddl.md#alter-table)), wherever the rename or its reverse stands among them:

```php
$alter->reverse()->toStatements(new MariaDbDialect());
// ['ALTER TABLE `accounts` ADD COLUMN `legacy` INT NULL, DROP INDEX `ix_plan`, DROP COLUMN `plan`', 'ALTER TABLE `accounts` RENAME TO `users`']
```

**MariaDB gives a foreign key an index of its own** where no index starts with the key's columns,
and dropping the key leaves that index behind. So the reverse of an added foreign key leaves the
table with one index more than it had, unless the statement adds an index of its own first, which
MariaDB then uses and the reverse drops:

```php
Table::alter('orders')
    ->index(Index::create('ix_orders_user')->columns(['user_id']))
    ->constraint(ForeignKey::create('fk_orders_user')->columns(['user_id'])->references('users', ['id']))
    ->reverse();
// MariaDB: ALTER TABLE `orders` DROP FOREIGN KEY `fk_orders_user`, DROP INDEX `ix_orders_user`
```

**A column added back goes last**, on every engine, so a table whose column was dropped and added
back holds its columns in another order: `id, a, b, c`, with `b` dropped and added back, becomes
`id, a, c, b`. A query that names its columns reads the table the same either way.

**An index on a dropped column** goes with it on MariaDB, which drops an index the column is the
only key of and takes the column out of one with more keys, and on PostgreSQL, which drops every
index that holds the column. SQLite refuses the `DROP COLUMN` while an index holds the column.

**PostgreSQL and SQLite drop an index only in a `DROP INDEX` of its own**, which `toStatements()`
gives `dropIndex()`, so their dialects refuse it in `toSql()`, as they refuse `index()`.

[↑ Back to top](#)
