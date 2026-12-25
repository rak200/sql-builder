[← Docs index](README.md)

# Schema diff — `Schema::diff()`

**`Schema::diff()` compares two definitions of a table and gives the `ALTER TABLE` that turns the
first into the second.** Both are `Table::create()` builders, one for the table as it is and one for
the table as it will be. The diff is a `Table::alter()` on the first one's name. It renders like any
other, through `toStatements()` where an engine takes it in more than one statement. Its
[`reverse()`](migrations.md) turns the table back, so a diff gives a [migration](#in-a-migration)
both its ways.

```php
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
```

## Contents

- [What it compares](#what-it-compares)
- [Renamed columns](#renamed-columns)
- [Reversing a diff](#reversing-a-diff)
- [In a migration](#in-a-migration)
- [On each engine](#on-each-engine)
- [What it refuses](#what-it-refuses)

[↑ Back to top](#)

## What it compares

**A column, an index or a constraint is the same one in both definitions when it has the same
name.** The table's comment is compared too. The diff drops what only the first definition has and
adds what only the second has. It changes a column, or the comment, that both have but define
differently. An index or a constraint that differs is dropped and added again, as no engine changes
one in place:

| In the definitions | The diff |
|--------------------|----------|
| a column only the first has | `dropColumn()`, given the column |
| a column only the second has | `addColumn()`, which puts it last |
| a column both define differently | `modifyColumn()`, given the column as it was |
| an index or a constraint only one has | `dropIndex()` or `dropConstraint()`, or `index()` or `constraint()` |
| an index or a constraint both define differently | dropped and added again, by its name |
| a different comment | `comment()`, given the comment as it was |
| a different character set or collation of the table | `charset()`, given them as they were, and `modifyColumn()` of each text column that names neither |
| a different name | `renameTo()`, within the table's schema |

```php
$before = Table::create('orders')
    ->column(Column::create('id', DataType::Int)->nullable(false))
    ->column(Column::create('user_id', DataType::Int))
    ->column(Column::create('legacy', DataType::Int))
    ->constraint(PrimaryKey::create('pk_orders')->columns(['id']))
    ->constraint(ForeignKey::create('fk_orders_user')->columns(['user_id'])->references('users', ['id']))
    ->index(Index::create('ix_orders_legacy')->columns(['legacy']));

$after = Table::create('orders')
    ->column(Column::create('id', DataType::BigInt)->nullable(false))
    ->column(Column::create('user_id', DataType::Int))
    ->column(Column::create('status', DataType::VarChar)->length(10)->nullable(false)->default('new'))
    ->constraint(PrimaryKey::create('pk_orders')->columns(['id']))
    ->constraint(ForeignKey::create('fk_orders_user')->columns(['user_id'])->references('users', ['id'])->onDelete(ForeignKeyAction::CASCADE))
    ->index(Index::create('ix_orders_status')->columns(['status']))
    ->comment('One row per order');

$diff = Schema::diff($before, $after);
// ALTER TABLE `orders` DROP INDEX `ix_orders_legacy`, DROP CONSTRAINT `fk_orders_user`, DROP COLUMN `legacy`,
//   MODIFY COLUMN `id` BIGINT NOT NULL, ADD COLUMN `status` VARCHAR(10) NOT NULL DEFAULT 'new',
//   ADD CONSTRAINT `fk_orders_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
//   ADD INDEX `ix_orders_status` (`status`), COMMENT 'One row per order'
```

**The operations run in an order that lets each one find what it names**:

1. What goes is dropped, under the names it had: indexes, then constraints, then columns. That way
   no key still holds a column when the column goes.
2. The table and its columns are renamed.
3. The table's character set changes, and then the columns both definitions have, under their new names.
4. What comes is added: columns, then constraints, then indexes, so that a key finds its columns.
5. The comment comes last.

**A difference is what the engine would keep differently**, and the default dialect's rendering is
what the diff compares:

- **A column compares by its whole definition, its comment included.** An empty comment counts as
  none.
- **A column of the primary key compares as `NOT NULL`**, which every engine makes it whether the
  definition says so or not. It also compares without its `primaryKey()` mark. A change to such a
  column renders without the mark, which would otherwise add the key a second time.
- **An `Enum` compares by its values, and by the type it names.** A type's own statements are not in a
  diff, which is of one table ([On each engine](#on-each-engine)).
- **An index compares by what it is, not by how its statement runs.** `table()`, `ifNotExists()`
  and `concurrently()` make no difference.
- **So does a constraint**, and `notValid()` makes no difference. A constraint the diff adds keeps
  it, so the rows the table holds are checked later, by
  [`validateConstraint()`](ddl.md#adding-to-a-table-in-use--notvalid).
- **A constraint with no name is the same as one that renders alike**, as no name tells them apart.

**The table's character set reaches its columns.** A text column that names neither a character set nor
a collation takes the table's, so where the table's differs the diff changes that column too, even where
both definitions write it alike. A column that names its own stays as it is. MariaDB writes the text of
each column again, and refuses to where a foreign key uses the column:

```php
$users = static fn (string $charset): Table => Table::create('users')
    ->column(Column::create('name', DataType::VarChar)->length(50))
    ->column(Column::create('code', DataType::Char)->length(2)->charset('ascii'))
    ->charset($charset);

Schema::diff($users('latin1'), $users('utf8mb4'));
// ALTER TABLE `users` CHARACTER SET `utf8mb4`, MODIFY COLUMN `name` VARCHAR(50) NULL
```

Where the first definition names no character set, the diff runs and cannot be reversed, as nothing says
what the table had. Where the second alone names none, the diff is refused, as nothing says what the
table should get.

**A column keeps its place.** The diff compares columns by name, so two definitions that list the
same columns in another order give no operation. A column the diff adds goes last. Two definitions
of the same table give an `ALTER TABLE` with no operation, whose `alterOperations` is empty. Like
any `ALTER TABLE` without one, it throws when rendered:

```php
Schema::diff($before, $before)->toSql(new MariaDbDialect());
// InvalidArgumentException: No ALTER TABLE operations defined.
```

[↑ Back to top](#)

## Renamed columns

**The diff never guesses a rename.** A column that only the first definition has is dropped, and
one that only the second has is added. A column renamed between them therefore loses its data,
unless the diff is told about it. `renamedColumns` maps each old name to its new one. The diff then
renames those columns, and changes whatever else differs about them:

```php
$mail = Table::create('users')
    ->column(Column::create('id', DataType::Int)->nullable(false)->primaryKey())
    ->column(Column::create('mail', DataType::VarChar)->length(100))
    ->index(Index::create('ix_users_mail')->columns(['mail'])->unique());

$email = Table::create('users')
    ->column(Column::create('id', DataType::Int)->nullable(false)->primaryKey())
    ->column(Column::create('email', DataType::VarChar)->length(320))
    ->index(Index::create('ix_users_mail')->columns(['email'])->unique());

Schema::diff($mail, $email, renamedColumns: ['mail' => 'email']);
// ALTER TABLE `users` RENAME COLUMN `mail` TO `email`, MODIFY COLUMN `email` VARCHAR(320) NULL

Schema::diff($mail, $email);
// ALTER TABLE `users` DROP INDEX `ix_users_mail`, DROP COLUMN `mail`, ADD COLUMN `email` VARCHAR(320) NULL,
//   ADD UNIQUE INDEX `ix_users_mail` (`email`) — what mail held is gone
```

**A key on a renamed column follows the rename.** An index, a primary key, a unique key or a
foreign key is the same key in both definitions if it names the column by its old name in the first
and by its new name in the second. Such a key stays. The same holds for a foreign key that
references its own table, when the table or the column it references is renamed. **A key over an
expression, and a `CHECK`, are dropped and added again around the rename.** They hold the column
inside an expression, and the diff does not rewrite expressions.

**The table needs no map for its own rename.** The second definition's name is the table's new
name. A definition in another schema is refused, as `renameTo()` renames a table within its schema.

[↑ Back to top](#)

## Reversing a diff

**Each operation of a diff holds what undoing it takes.** A dropped column, index or constraint is
held by its definition. A changed column, and the comment, hold what they were, through the `from`
of [`modifyColumn()`](ddl.md#alter-table) and [`comment()`](ddl.md#comments--comment). So the
diff's `reverse()` runs from the second definition back to the first:

```php
$diff->reverse();
// ALTER TABLE `orders` COMMENT '', DROP INDEX `ix_orders_status`, DROP CONSTRAINT `fk_orders_user`, DROP COLUMN `status`,
//   MODIFY COLUMN `id` INT NOT NULL, ADD COLUMN `legacy` INT NULL,
//   ADD CONSTRAINT `fk_orders_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`), ADD INDEX `ix_orders_legacy` (`legacy`)
```

**The reverse gives the definition back, not the data.** A dropped column comes back empty, and
last. A constraint added with no name cannot be dropped by one, so a diff that adds one runs
forward, and its `reverse()` refuses with an `IrreversibleException`.

[↑ Back to top](#)

## In a migration

**A migration that changes a table takes only the table's two definitions**: the diff is its way
forward, and the diff's reverse its way back. Among other statements, a diff is undone
[as the rest of the list is](migrations.md#undoing-a-list-of-statements). A diff takes
[`lock()` and `algorithm()`](ddl.md#changing-a-table-in-use--lock-and-algorithm) as any `ALTER TABLE`
does, and its reverse keeps them:

```php
$diff->toStatements(new PostgresDialect());
// ['DROP INDEX "ix_orders_legacy"', 'ALTER TABLE "orders" DROP CONSTRAINT "fk_orders_user", DROP COLUMN "legacy", ...',
//   'CREATE INDEX "ix_orders_status" ON "orders" ("status")', 'COMMENT ON TABLE "orders" IS \'One row per order\'']

$diff->reverse()->toStatements(new PostgresDialect());
// ['COMMENT ON TABLE "orders" IS \'\'', 'DROP INDEX "ix_orders_status"', 'ALTER TABLE "orders" DROP CONSTRAINT "fk_orders_user", ...',
//   'CREATE INDEX "ix_orders_legacy" ON "orders" ("legacy")']
```

[↑ Back to top](#)

## On each engine

**On MariaDB some operations of a diff take an `ALTER TABLE` of their own.** `toStatements()` splits
the diff there. `toSql()` renders one statement, so it refuses each case:

- **A change to a column, or its drop, beside the column's rename.** MariaDB refuses it whichever
  name the change uses and whichever operation comes first, on 12.3 as on 13.1.
- **A `CHECK` added under the name of a foreign key the same statement drops.** MariaDB refuses it on
  both too.
- **The table's rename, beside any other operation.** MariaDB runs it, and can lose the table's
  foreign keys to it without a word, the ones that are the same in both definitions included
  ([MDEV-25885](https://jira.mariadb.org/browse/MDEV-25885), open). So the rename runs last, after
  the other operations, which keep their order and name the table as it was
  ([DDL](ddl.md#alter-table)).

```php
$renamed = Schema::diff($mail, $email, renamedColumns: ['mail' => 'email']);

$renamed->toStatements(new MariaDbDialect());
// ['ALTER TABLE `users` RENAME COLUMN `mail` TO `email`', 'ALTER TABLE `users` MODIFY COLUMN `email` VARCHAR(320) NULL']

$renamed->toSql(new MariaDbDialect());
// UnsupportedFeatureException: ...

$notes = static fn (): Table => Table::create('notes')->column(Column::create('owner_id', DataType::Int));
$owned = $notes()->constraint(ForeignKey::create('notes_owner')->columns(['owner_id'])->references('users', ['id']));
$checked = $notes()->constraint(Check::create('notes_owner')->condition(Expr::gt('owner_id', 0)));

Schema::diff($owned, $checked)->toStatements(new MariaDbDialect());
// ['ALTER TABLE `notes` DROP FOREIGN KEY `notes_owner`', 'ALTER TABLE `notes` ADD CONSTRAINT `notes_owner` CHECK ((`owner_id` > 0))']

$legacy = Table::create('old_orders')->column(Column::create('id', DataType::Int)->nullable(false));
$orders = Table::create('orders')->column(Column::create('id', DataType::BigInt)->nullable(false));

Schema::diff($legacy, $orders)->toStatements(new MariaDbDialect());
// ['ALTER TABLE `old_orders` MODIFY COLUMN `id` BIGINT NOT NULL', 'ALTER TABLE `old_orders` RENAME TO `orders`']
```

**A foreign key that changes stays in the diff's one statement.** The diff drops it by its
definition, which renders `DROP FOREIGN KEY`, and MariaDB takes the new one of the same name beside
that:

```php
$diff->toSql(new MariaDbDialect());
// ALTER TABLE `orders` DROP INDEX `ix_orders_legacy`, DROP FOREIGN KEY `fk_orders_user`, DROP COLUMN `legacy`,
//   MODIFY COLUMN `id` BIGINT NOT NULL, ADD COLUMN `status` VARCHAR(10) NOT NULL DEFAULT 'new',
//   ADD CONSTRAINT `fk_orders_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
//   ADD INDEX `ix_orders_status` (`status`), COMMENT 'One row per order'
```

**PostgreSQL** splits a diff as it splits any `ALTER TABLE` ([DDL](ddl.md#alter-table)): a rename
alone, an index or a comment apart, and the changes of type ahead of the changes of a
[generated column's expression](ddl.md#generated-columns--generatedas). It changes a column through `ALTER COLUMN`, and leaves out
a type that both definitions give, as PostgreSQL refuses to write one again where a view uses the
column. A column that differs in its comment alone gets the comment's statement, and no
`ALTER TABLE`. An identity column that a diff changes, and that was an identity before, stays one,
and the change leaves out its default, which PostgreSQL refuses to set or drop on an identity. A
diff that makes a column an identity, or ends one, is refused, as either is an operation of its own
there. So is one that changes a column between written, stored and virtual, which takes
[dropping it and adding it again](ddl.md#generated-columns--generatedas).

```php
$plan = static fn (): Column => Column::create('plan', DataType::VarChar)->length(10);

Schema::diff(
    Table::create('users')->columns($plan(), Column::create('visits', DataType::Int)->comment('Since 2020')),
    Table::create('users')->columns($plan()->nullable(false)->default('free'), Column::create('visits', DataType::Int)->comment('In all'))
)->toStatements(new PostgresDialect());
// ['ALTER TABLE "users" ALTER COLUMN "plan" SET NOT NULL, ALTER COLUMN "plan" SET DEFAULT \'free\'',
//   'COMMENT ON COLUMN "users"."visits" IS \'In all\'']
```

**PostgreSQL keeps the values of an `Enum` in its [type](ddl.md#enumerated-type)**, which no change of a
table reaches. So a diff of the values alone changes them on MariaDB, and leaves them there. The
type's own statement goes in the migration beside the diff, where the engine has one:

```php
$orders = static fn (string ...$values): Table => Table::create('orders')
    ->column(Column::create('status', DataType::Enum)->values(array_values($values))->enumType('order_status'));
$sent = Schema::diff($orders('new', 'paid'), $orders('new', 'paid', 'sent'));

$sent->toSql(new MariaDbDialect());
// ALTER TABLE `orders` MODIFY COLUMN `status` ENUM('new', 'paid', 'sent') NULL
$sent->toSql(new PostgresDialect());
// ALTER TABLE "orders" ALTER COLUMN "status" DROP NOT NULL, ALTER COLUMN "status" DROP DEFAULT
EnumType::alter('order_status')->addValue('sent')->toSql(new PostgresDialect());
// ALTER TYPE "order_status" ADD VALUE 'sent'
```

**SQLite** runs a diff that adds, drops and renames, one operation per statement. Its dialect
refuses a diff that changes a column or a constraint, as SQLite changes neither without building a
new table:

```php
$users = Table::create('users')
    ->column(Column::create('id', DataType::Int)->nullable(false)->primaryKey())
    ->column(Column::create('mail', DataType::VarChar)->length(100))
    ->column(Column::create('legacy', DataType::Int));

$accounts = Table::create('accounts')
    ->column(Column::create('id', DataType::Int)->nullable(false)->primaryKey())
    ->column(Column::create('email', DataType::VarChar)->length(100))
    ->column(Column::create('plan', DataType::VarChar)->length(10));

Schema::diff($users, $accounts, renamedColumns: ['mail' => 'email'])->toStatements(new SqliteDialect());
// ['ALTER TABLE `users` DROP COLUMN `legacy`', 'ALTER TABLE `users` RENAME TO `accounts`',
//   'ALTER TABLE `accounts` RENAME COLUMN `mail` TO `email`', 'ALTER TABLE `accounts` ADD COLUMN `plan` VARCHAR(10) NULL']

$diff->toStatements(new SqliteDialect());
// UnsupportedFeatureException: SQLite has no ALTER TABLE ... DROP CONSTRAINT; build a new table and copy the rows instead.
```

[↑ Back to top](#)

## What it refuses

**`Schema::diff()` throws an `InvalidArgumentException` for what no `ALTER TABLE` can do from the
definitions it is given**:

- a definition that is not from `Table::create()`, such as a `Table::alter()`, which holds changes
  rather than a table;
- a second definition in another schema than the first;
- a rename of a column the first definition does not have, to one the second does not have, to a
  name the first already has, or to a name another column is renamed to;
- a constraint with no name that the second definition does not have, as no name drops it; name it
  in both definitions;
- a column that gains or loses its `primaryKey()` mark. That mark names no key to drop, so give the
  table a `PrimaryKey` with a name.

```php
Schema::diff($mail, $email, renamedColumns: ['email' => 'mail']);
// InvalidArgumentException: diff() renames email to mail, and users has no column email.

Schema::diff(
    Table::create('users')->column(Column::create('id', DataType::Int)),
    Table::create('users')->column(Column::create('id', DataType::Int)->primaryKey()),
);
// InvalidArgumentException: diff() would change the primary key of id through its primaryKey() mark, which names no key to drop;
//   give the table a PrimaryKey with a name.
```

[↑ Back to top](#)
