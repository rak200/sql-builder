[← Docs index](README.md)

# Set operations (UNION, EXCEPT, INTERSECT)

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
```

`Set` wraps two or more queries with set operators, each a `Select` or a `Set` of its own. Start with `Set::create($first)` and chain `union()` / `except()` / `intersect()` for each additional operand; each keeps duplicate rows with `all: true`. A `Set` goes wherever a `Select` does ([A set as a relation](#a-set-as-a-relation)).

## Contents

- [UNION](#union)
- [EXCEPT](#except)
- [INTERSECT](#intersect)
- [Chaining](#chaining)
- [ORDER BY / LIMIT / OFFSET on the combined result](#order-by--limit--offset-on-the-combined-result)
- [Set as a CTE body](#set-as-a-cte-body)
- [A set as a relation](#a-set-as-a-relation)
- [On MariaDB](#on-mariadb)
- [On SQLite](#on-sqlite)
- [Prepared statements](#prepared-statements)

[↑ Back to top](#)

## UNION

```php
$active   = Select::create()->select('id')->from('users')->where(Expr::binary('active', Binary::Eq, 1));
$inactive = Select::create()->select('id')->from('users')->where(Expr::binary('active', Binary::Eq, 0));

Set::create($active)->union($inactive);
// (SELECT `id` FROM `users` WHERE (`active` = 1)) UNION (SELECT `id` FROM `users` WHERE (`active` = 0))

// UNION ALL — preserves duplicates
Set::create($active)->union($inactive, all: true);
// ... UNION ALL ...
```

[↑ Back to top](#)

## EXCEPT

Rows in the running result that are *not* in the operand:

```php
$all    = Select::create()->select('id')->from('users');
$banned = Select::create()->select('user_id')->from('bans');

Set::create($all)->except($banned);
// (SELECT ...) EXCEPT (SELECT ...)
```

`EXCEPT ALL` keeps duplicates: each copy of a row in the operand removes one copy from the running
result. A product bought three times and returned once is left twice:

```php
$purchased = Select::create()->select('product_id')->from('purchases');
$returned  = Select::create()->select('product_id')->from('returns');

Set::create($purchased)->except($returned, all: true);
// (SELECT `product_id` FROM `purchases`) EXCEPT ALL (SELECT `product_id` FROM `returns`)
```

MariaDB has it from 10.5 ([On MariaDB](#on-mariadb)), and SQLite has no form of it
([On SQLite](#on-sqlite)).

[↑ Back to top](#)

## INTERSECT

Rows present in both:

```php
$premium = Select::create()->select('user_id')->from('subscriptions');

Set::create($premium)->intersect($active);
// (SELECT ...) INTERSECT (SELECT ...)
```

`INTERSECT ALL` keeps a row as many times as the side with fewer copies holds it, with the same
reach as `EXCEPT ALL`:

```php
Set::create($purchased)->intersect($returned, all: true);
// (SELECT `product_id` FROM `purchases`) INTERSECT ALL (SELECT `product_id` FROM `returns`)
```

[↑ Back to top](#)

## Chaining

Operators can be mixed and chained, and a chain is evaluated left to right on every dialect. The standard, PostgreSQL and MariaDB give `INTERSECT` precedence over `UNION` and `EXCEPT`, and `INTERSECT ALL` the same precedence, which the parentheses around each operand do not change, so the running result goes in parentheses of its own before an `INTERSECT` or an `INTERSECT ALL` that follows either of them:

```php
Set::create($all)
    ->union($active)
    ->union($inactive, all: true)
    ->except($banned)
    ->intersect($premium);
// ((SELECT ...) UNION (SELECT ...) UNION ALL (SELECT ...) EXCEPT (SELECT ...)) INTERSECT (SELECT ...)
```

Without them, PostgreSQL and MariaDB would intersect `$banned` with `$premium` first, and return other rows with no error.

[↑ Back to top](#)

## ORDER BY / LIMIT / OFFSET on the combined result

```php
$customers = Select::create()->select('name')->from('customers');
$suppliers = Select::create()->select('name')->from('suppliers');

Set::create($customers)
    ->union($suppliers)
    ->orderBy('name')
    ->limit(50)
    ->offset(0);
// (SELECT ...) UNION (SELECT ...) ORDER BY `name` ASC LIMIT 50 OFFSET 0
```

These clauses apply to the **combined** result, not to any individual operand. To order an operand internally, do it inside that `Select` itself.

A set takes `page()`, `toCount()` and `toExists()` as a `Select` does ([Pagination](select.md#pagination)). The count and the test read the set without its own ORDER BY, LIMIT and OFFSET, and an operand keeps its own:

```php
$names = Set::create($customers)->union($suppliers)->orderBy('name')->page(2, perPage: 50);
// (SELECT ...) UNION (SELECT ...) ORDER BY `name` ASC LIMIT 50 OFFSET 50
$names->toCount();
// SELECT COUNT(*) AS `COUNT` FROM ((SELECT `name` FROM `customers`) UNION (SELECT `name` FROM `suppliers`)) AS `counted`
```

[↑ Back to top](#)

## Set as a CTE body

A `Set` is a valid CTE body — required for recursive CTEs:

```php
$base = Select::create()->select(Expr::val(1)->as('n'));
$step = Select::create()
    ->select(Expr::raw('n + 1'))
    ->from('numbers')
    ->where(Expr::binary('n', Binary::Lt, 10));

Select::create()
    ->withRecursive('numbers', Set::create($base)->union($step, all: true), ['n'])
    ->select('n')
    ->from('numbers');
// WITH RECURSIVE `numbers` (`n`) AS ((SELECT ...) UNION ALL (SELECT ...)) SELECT `n` FROM `numbers`
```

[↑ Back to top](#)

## A set as a relation

A set operation yields rows as a `SELECT` does, and each place that takes a `Select` takes a `Set`:

```php
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dml\Insert;

$names = Set::create(Select::create()->select('name')->from('customers'))
    ->union(Select::create()->select('name')->from('suppliers'));

Select::create()->select('name')->from($names, 'n');
// SELECT `name` FROM ((SELECT `name` FROM `customers`) UNION (SELECT `name` FROM `suppliers`)) AS `n`
Select::create()->from('mailings')->where(Expr::in('name', $names));
// ... WHERE (`name` IN ((SELECT `name` FROM `customers`) UNION (SELECT `name` FROM `suppliers`)))
Insert::create()->into('contacts')->columns('name')->select($names);
// INSERT INTO `contacts` (`name`) (SELECT `name` FROM `customers`) UNION (SELECT `name` FROM `suppliers`)
View::create('contacts')->query($names);
// CREATE VIEW `contacts` AS (SELECT `name` FROM `customers`) UNION (SELECT `name` FROM `suppliers`)
Set::create(Select::create()->select('name')->from('leads'))->except($names);
// (SELECT `name` FROM `leads`) EXCEPT ((SELECT `name` FROM `customers`) UNION (SELECT `name` FROM `suppliers`))
```

The places are `from()` and every join, where it needs an alias as a `Select` does; `Expr::subquery()`, `Expr::exists()` and the value side of a value predicate such as `Expr::in()`; `Insert::select()`; `View::query()`; `Merge::using()`; and `create()`, `union()`, `except()` and `intersect()` of another set. There, the parentheses around it keep it one operand: the operators around it apply to its result, whatever precedence they have.

[↑ Back to top](#)

## On MariaDB

MariaDB parses no `WITH` inside an operand in parentheses, wherever the operand stands in the set. The MariaDB dialects read an operand with a `WITH` of its own from a derived table instead, which MariaDB requires to be named:

```php
$counted = Select::create()->with('c', Select::create()->select(Expr::val(1)->as('n')))->select('n')->from('c');

Set::create($counted)->union(Select::create()->select(Expr::val(2)->as('n')))->toSql(new MariaDbDialect());
// (SELECT * FROM (WITH `c` AS (SELECT 1 AS `n`) SELECT `n` FROM `c`) AS `operand`) UNION (SELECT 2 AS `n`)
```

A derived table needs distinct column names, so such an operand cannot select two columns of one name.

**`EXCEPT ALL` and `INTERSECT ALL` arrived in MariaDB 10.5**, and 10.4 rejects both as a syntax
error. The MariaDB dialect renders them from 10.5, and refuses them below it or with no version:

```php
Set::create($purchased)->except($returned, all: true)->toSql(new MariaDbDialect('10.4'));
// UnsupportedFeatureException: MariaDB supports EXCEPT ALL from 10.5, and this dialect renders for 10.4.
Set::create($purchased)->except($returned, all: true)->toSql(new MariaDbDialect('10.5'));
// (SELECT `product_id` FROM `purchases`) EXCEPT ALL (SELECT `product_id` FROM `returns`)
```

[↑ Back to top](#)

## On SQLite

SQLite rejects an operand in parentheses, so the SQLite dialect renders each one bare:

```php
Set::create($active)->union($inactive)->toSql(new SqliteDialect());
// SELECT `id` FROM `users` WHERE (`active` = 1) UNION SELECT `id` FROM `users` WHERE (`active` = 0)
```

An operand with a `WITH`, an `ORDER BY`, a `LIMIT` or an `OFFSET` of its own cannot go bare, since SQLite would reject the clause there or apply it to the whole set. The dialect renders such an operand as a subquery instead, which keeps the clause its own:

```php
$newest = Select::create()->select('id')->from('users')->orderBy('created_at', Direction::DESC)->limit(10);

Set::create($newest)->union($inactive)->toSql(new SqliteDialect());
// SELECT * FROM (SELECT `id` FROM `users` ORDER BY `created_at` DESC LIMIT 10) UNION SELECT `id` FROM ...
```

An operand that is a set operation of its own becomes a subquery too. Bare, it would join the chain around it, and SQLite would evaluate it as part of the chain:

```php
Set::create($active)->except(Set::create($inactive)->union($banned))->toSql(new SqliteDialect());
// SELECT `id` FROM `users` WHERE (`active` = 1) EXCEPT SELECT * FROM (SELECT `id` FROM ... UNION SELECT `user_id` FROM `bans`)
```

Bare, the operators apply strictly left to right: SQLite gives `INTERSECT` no precedence over `UNION` and `EXCEPT`. So the dialect also leaves out the parentheses other engines need before an `INTERSECT`, which SQLite would reject, and a chain returns the same rows as on the others.

**SQLite has no `EXCEPT ALL` or `INTERSECT ALL`**, and the dialect refuses both. Numbering the
copies of each row with `ROW_NUMBER()`, partitioned by every column the operands select, makes each
copy a row of its own, so the plain operator keeps or removes each copy as the `ALL` form would,
copies of NULL included:

```php
Set::create($purchased)->except($returned, all: true)->toSql(new SqliteDialect());
// UnsupportedFeatureException: SQLite does not support EXCEPT ALL; number the copies of each row in both operands with ROW_NUMBER() OVER (PARTITION BY every column), and use EXCEPT.

$copies = static fn (string $table): Select => Select::create()
    ->select('product_id', Expr::over(Expr::func('ROW_NUMBER'), Window::create()->partitionBy('product_id'))->as('copy'))
    ->from($table);

Select::create()
    ->select('product_id')
    ->from(Set::create($copies('purchases'))->except($copies('returns')), 'kept')
    ->toSql(new SqliteDialect());
// SELECT `product_id` FROM (SELECT `product_id`, ROW_NUMBER() OVER (PARTITION BY `product_id`) AS `copy` FROM `purchases` EXCEPT SELECT `product_id`, ROW_NUMBER() OVER (PARTITION BY `product_id`) AS `copy` FROM `returns`) AS `kept`
```

[↑ Back to top](#)

## Prepared statements

```php
$prepared = Set::create($active)->union($inactive)->prepare(new DefaultDialect());

$prepared->sql;        // (SELECT `id` FROM `users` WHERE (`active` = ?)) UNION (SELECT ... WHERE (`active` = ?))
$prepared->parameters; // [1, 0]
```

The binder threads through both operands; parameter values from each `Select` end up in `$prepared->parameters` in declaration order.

[↑ Back to top](#)
