[← Docs index](README.md)

# Statements

**Every builder of a whole statement is a `Statement`**, the type for code that receives a builder it
did not build: what runs a migration, logs a query, or renders a fixture on each engine in a test. A
`Statement` renders for the dialect that code has, whichever builder it is.

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
```

## Contents

- [Which builder is which](#which-builder-is-which)
- [Rendering a statement](#rendering-a-statement)
- [Running a list of them](#running-a-list-of-them)
- [A statement of your own](#a-statement-of-your-own)

[↑ Back to top](#)

## Which builder is which

| Builder | Its type, a `Statement` too | What that adds |
|---------|-----------------------------|----------------|
| `Select`, `Set`, `Insert`, `Update`, `Delete`, `Merge` | `PreparableStatement` | `prepare()`, its values apart from its SQL |
| `Table`, `Index`, `View`, `Sequence`, `EnumType`, `Schema`, `Grant`, `Revoke` | [`Reversible`](migrations.md) | `reverse()`, the statement that undoes it |

**A fragment is none of them.** An `Expr`, a `Join`, a `Cte`, a `Column` definition or a constraint has
a `toSql()` as well, but no server runs one by itself, so a function that takes a `Statement` refuses
it. `ExpressionInterface`, which a statement and a fragment share, is PHP's `Stringable` and no more:
code that takes one can only cast it to a string, which renders in the default dialect, no engine's
own.

[↑ Back to top](#)

## Rendering a statement

| Method | What it gives |
|--------|---------------|
| `toStatements(Dialect)` | the statements that run it, in order, each to be sent to the server on its own |
| `toSql(Dialect)` | the one statement it is, refused where the engine takes it only as several |
| `prepare(Dialect)`, of a `PreparableStatement` | a [`PreparedStatement`](prepared-statements.md): its SQL, with a `?` for each value, and the values |
| `__toString()` | `toSql()` in the default dialect |

`toStatements()` is a list of one for every builder but two, which an engine may take only as several:
a `Table`, [often](ddl.md#statements), and a `Revoke`, on MariaDB where it takes
[every privilege and the grant option](ddl.md#passing-privileges-on--withgrantoption):

```php
$render = static fn (Statement $statement, Dialect $dialect): array => $statement->toStatements($dialect);

$orders = Table::create('orders')
    ->column(Column::create('user_id', DataType::Int))
    ->index(Index::create('ix_orders_user')->columns(['user_id']));

$render($orders, new MariaDbDialect());
// ['CREATE TABLE `orders` (`user_id` INT NULL, INDEX `ix_orders_user` (`user_id`))']

$render($orders, new PostgresDialect());
// ['CREATE TABLE "orders" ("user_id" INT NULL)', 'CREATE INDEX "ix_orders_user" ON "orders" ("user_id")']

$render(Column::create('user_id', DataType::Int), new PostgresDialect());
// TypeError: ... must be of type Rak200\SqlBuilder\Common\Statement, Rak200\SqlBuilder\Ddl\Column given...
```

**Run a `PreparableStatement` through `prepare()`.** `toStatements()` and `toSql()` write its values
into the SQL, which is [for reading](security.md#values-rendered-inline), and refuse an
`Expr::param()`, which only `prepare()` renders.

**A DDL builder has no `prepare()`, and always writes its values inline.** PostgreSQL and SQLite bind
no value in a definition, and MariaDB binds one only in parts of it: a column's default, a `CHECK` or a
generated column, and not a comment or a view.

[↑ Back to top](#)

## Running a list of them

**Render every statement before running the first.** What an engine lacks, its dialect refuses while it
renders, so a list that holds such a statement stops there, with the database as it was:

```php
$run = static function (PDO $pdo, Statement ...$statements): void {
    $dialect = Dialect::fromPdo($pdo);
    $rendered = [];

    foreach ($statements as $statement) {
        if ($statement instanceof PreparableStatement) {
            $rendered[] = $statement->prepare($dialect);
        } else {
            array_push($rendered, ...$statement->toStatements($dialect));
        }
    }

    foreach ($rendered as $one) {
        if ($one instanceof PreparedStatement) {
            $one->bindTo($pdo->prepare($one->sql))->execute();
        } else {
            $pdo->exec($one);
        }
    }
};

$pdo = new PDO('sqlite::memory:');
$run($pdo, $orders, Insert::create()->into('orders')->columns('user_id')->values(7));

$pdo->query('SELECT user_id FROM orders')->fetchAll(PDO::FETCH_COLUMN); // [7]
```

[Migrations](migrations.md#undoing-a-list-of-statements) has how a list of DDL statements is undone, and
what a transaction undoes on each engine.

[↑ Back to top](#)

## A statement of your own

**SQL the library has no builder for is a `Statement` in a class of your own**, and then goes wherever
the others do. `Expr::raw()` and `Expr::sql()` hold such SQL, but either is a fragment as often as a
statement, and only whoever writes the text knows which. The `SingleStatement` trait gives the class
the `toStatements()` of a builder that is one statement on every dialect:

```php
final class RawStatement implements PreparableStatement
{
    use SingleStatement;

    public function __construct(private readonly Expr $sql) {}

    public function toSql(Dialect $dialect): string
    {
        return $this->sql->toSql($dialect);
    }

    public function prepare(Dialect $dialect): PreparedStatement
    {
        return $this->sql->prepare($dialect);
    }

    public function __toString(): string
    {
        return (string) $this->sql;
    }
}

$run($pdo, new RawStatement(Expr::raw('PRAGMA foreign_keys = ON')), new RawStatement(Expr::sql('ATTACH ? AS archive', ':memory:')));

$pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_COLUMN, 1); // ['main', 'archive']
```

[↑ Back to top](#)
