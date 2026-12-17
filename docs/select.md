[← Docs index](README.md)

# SELECT

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
```

`Select::create()` returns a fluent builder. Every method returns `static` so you can chain freely. The builder is a thin state container — it does no rendering until you call `__toString()` or `toSql($dialect)`. `clone` gives an independent copy, its columns, joins, groups, orders and CTEs included, so one definition can grow into several queries.

## Contents

- [Projection](#projection)
- [FROM](#from)
- [JOIN family](#join-family)
- [LATERAL joins](#lateral-joins)
- [WHERE](#where)
- [GROUP BY (with extensions)](#group-by-with-extensions)
- [HAVING](#having)
- [ORDER BY](#order-by)
- [LIMIT and OFFSET](#limit-and-offset)
- [Common Table Expressions (WITH)](#common-table-expressions-with)
- [Window functions (OVER)](#window-functions-over)
- [Subqueries](#subqueries)
- [Rendering](#rendering)

[↑ Back to top](#)

## Projection

```php
Select::create()
    ->select('id', 'name', 'email')
    ->from('users');
// SELECT `id`, `name`, `email` FROM `users`

// Pass expressions directly for aliases, raw SQL, aggregates:
Select::create()
    ->select(
        Expr::col('email', 'contact'),
        Expr::raw('UPPER(name)'),
        Expr::count('*')->as('total'),
    )
    ->from('users');
```

`distinct()` toggles the `DISTINCT` modifier:

```php
Select::create()->distinct()->select('email')->from('users');
// SELECT DISTINCT `email` FROM `users`
```

If you omit `select()` entirely you get `SELECT *`.

[↑ Back to top](#)

## FROM

```php
Select::create()->from('users');                 // ... FROM `users`
Select::create()->from('users', 'u');            // ... FROM `users` AS `u`

// Subquery in FROM — alias is required.
$sub = Select::create()->select('id')->from('orders');
Select::create()->from($sub, 'recent_orders');
// ... FROM (SELECT `id` FROM `orders`) AS `recent_orders`
```

[↑ Back to top](#)

## JOIN family

Every join type has a dedicated method. All accept either a table name or a subquery, an optional alias, and an `ExpressionInterface` ON predicate.

```php
$on = Expr::binary('u.role_id', Binary::Eq, Expr::ref('r.id'));

Select::create()->from('users', 'u')->join('roles', 'r', $on);       // ... INNER JOIN `roles` AS `r` ON ...
Select::create()->from('users', 'u')->leftJoin('roles', 'r', $on);   // ... LEFT JOIN `roles` AS `r` ON ...
Select::create()->from('users', 'u')->rightJoin('roles', 'r', $on);  // ... RIGHT JOIN `roles` AS `r` ON ...
Select::create()->from('users', 'u')->fullJoin('roles', 'r', $on);   // ... FULL JOIN `roles` AS `r` ON ...
Select::create()->from('users', 'u')->crossJoin('roles', 'r');       // ... CROSS JOIN `roles` AS `r` — no ON
```

**NATURAL** joins auto-pair columns of the same name:

```php
Select::create()->from('users')->naturalJoin('roles');
Select::create()->from('users')->naturalLeftJoin('roles');
Select::create()->from('users')->naturalRightJoin('roles');
Select::create()->from('users')->naturalFullJoin('roles');
```

**USING** joins take a column list (each becomes a bare identifier):

```php
Select::create()->from('users', 'u')->joinUsing('accounts', ['account_id'], 'a');
// ... FROM `users` AS `u` INNER JOIN `accounts` AS `a` USING (`account_id`)
```

Variants: `leftJoinUsing`, `rightJoinUsing`, `fullJoinUsing`.

**Each of these methods appends a `Join`** (`Rak200\SqlBuilder\Common\Join`) of a `JoinType`: `INNER`, `LEFT`, `RIGHT`, `FULL` or `CROSS`. A `Join` can also be built directly and configured with `on()`, `natural()`, `using()` and `lateral()`, so `naturalLeftJoin()` is a `LEFT` join with `natural()` set. Before it renders, `validate()` refuses what SQL does not allow: a NATURAL join with ON or USING, ON together with USING, a CROSS join with either, an empty USING list, and LATERAL with NATURAL or USING.

**The MariaDB dialects refuse a `FULL` join**, `fullJoinUsing()` and `naturalFullJoin()` included: MariaDB has no full outer join, and reads `FULL` as an alias for the table before it, which turns the statement into an inner join. SQLite has `RIGHT` and `FULL` joins from 3.39, and rejects them before it.

[↑ Back to top](#)

## LATERAL joins

`LATERAL` lets the right-hand subquery reference columns from earlier FROM items — common with set-returning functions and correlated subqueries.

```php
$recentOrders = Select::create()
    ->select('order_id')
    ->from('orders')
    ->where(Expr::binary('orders.user_id', Binary::Eq, Expr::ref('u.id')))
    ->limit(5);

Select::create()
    ->select('u.id', 'recent.order_id')
    ->from('users', 'u')
    ->lateralJoin($recentOrders, 'recent', Expr::raw('TRUE'));
// ... FROM `users` AS `u` INNER JOIN LATERAL (SELECT ...) AS `recent` ON TRUE
```

Variants: `leftLateralJoin()`, `crossLateralJoin()` (no `ON` needed). Supported on PostgreSQL. MariaDB and SQLite have no lateral join, so their dialects refuse it with `UnsupportedFeatureException`.

[↑ Back to top](#)

## WHERE

```php
Select::create()
    ->from('users')
    ->where(Expr::binary('active', Binary::Eq, 1));
// ... WHERE (`active` = 1)

// Compose with andWhere() / orWhere():
Select::create()
    ->from('users')
    ->where(Expr::binary('active', Binary::Eq, 1))
    ->andWhere(Expr::eq('role', 'admin'))
    ->orWhere(Expr::like('email', '%@example.com'));
// ... WHERE (((`active` = 1) AND (`role` = 'admin')) OR (`email` LIKE '%@example.com'))

// Match each column of a map with its value, every value bound:
Select::create()
    ->from('users')
    ->whereEquals(['status' => 'open', 'role' => ['admin', 'editor'], 'deleted_at' => null]);
// sql: ... WHERE (((`status` = ?) AND (`role` IN (?, ?))) AND (`deleted_at` IS NULL))
// parameters: ['open', 'admin', 'editor']
```

`andWhere()` is an alias for `where()`; both AND-compose. `orWhere()` OR-composes. For more control over grouping, build the predicate explicitly with `Expr::and()` / `Expr::or()` and pass it to `where()` once.

`whereEquals()` AND-composes the predicate [`Expr::equals()`](expressions.md#value-predicates) builds: a list becomes `IN`, `null` becomes `IS NULL`, and every value is a value, a string included, where `Expr::binary()` would read a string as a column. An empty map, as a request with no filter gives, adds no condition. The keys are names, so take them from the columns you allow a filter on ([Security](security.md#names)).

[↑ Back to top](#)

## GROUP BY (with extensions)

```php
Select::create()
    ->select('region', Expr::count('*')->as('total'))
    ->from('sales')
    ->groupBy('region');
// ... GROUP BY `region`

// With grouping extensions
Select::create()
    ->select('region', 'product', Expr::sum('amount'))
    ->from('sales')
    ->groupBy(Expr::rollup('region', 'product'));
// ... GROUP BY ROLLUP (`region`, `product`)

Select::create()
    ->select('region', 'product', Expr::sum('amount'))
    ->from('sales')
    ->groupBy(Expr::groupingSets(['region', 'product'], ['region'], []));
// ... GROUP BY GROUPING SETS ((`region`, `product`), (`region`), ())
```

You can mix plain columns and grouping extensions in one call: `->groupBy('region', Expr::rollup('product'))`.

On MariaDB only `ROLLUP` has a form, `WITH ROLLUP`, which covers the whole clause. The MariaDB dialects render a `GROUP BY` that is one `ROLLUP` over plain expressions that way, and refuse everything else: a `ROLLUP` mixed with other items or beside `ORDER BY`, `CUBE`, and `GROUPING SETS`. SQLite has none of the three, and its dialect refuses them all.

[↑ Back to top](#)

## HAVING

```php
Select::create()
    ->select('user_id', Expr::count('*')->as('orders'))
    ->from('orders')
    ->groupBy('user_id')
    ->having(Expr::binary(Expr::raw('COUNT(*)'), Binary::Gt, 5));
// ... HAVING (COUNT(*) > 5)
```

Successive `having()` calls AND-compose.

[↑ Back to top](#)

## ORDER BY

```php
Select::create()
    ->from('users')
    ->orderBy('name', Direction::ASC)
    ->orderBy('created_at', Direction::DESC, Nulls::LAST);
// ... ORDER BY `name` ASC, `created_at` DESC NULLS LAST
```

`Direction` cases: `ASC`, `DESC`. `Nulls` cases: `FIRST`, `LAST` (optional). MariaDB has no `NULLS` clause, so its dialects emulate it: `NULLS LAST` on `created_at` renders `` `created_at` IS NULL ASC, `created_at` DESC ``.

Each call appends an `Order` (`Rak200\SqlBuilder\Common\Order`). Built directly, it takes the same three arguments, and `nullsFirst()` and `nullsLast()` set the NULL placement afterwards:

```php
new Order('created_at', Direction::DESC)->nullsLast();
// `created_at` DESC NULLS LAST
```

[↑ Back to top](#)

## LIMIT and OFFSET

```php
Select::create()->from('users')->limit(20)->offset(40);
// ... LIMIT 20 OFFSET 40

Select::create()->from('users')->offset(40);
// default, SQLite: ... LIMIT -1 OFFSET 40
// MariaDB:         ... LIMIT 18446744073709551615 OFFSET 40
// PostgreSQL:      ... FROM "users" OFFSET 40
```

An OFFSET given alone renders after the dialect's unbounded LIMIT, because SQLite and MariaDB parse OFFSET only after a LIMIT and each takes a different one; PostgreSQL rejects both and takes the OFFSET alone. `Set::offset()` renders the same way.

Both reject negative values with `InvalidArgumentException`.

[↑ Back to top](#)

## Common Table Expressions (WITH)

```php
$totals = Select::create()
    ->select('user_id', Expr::count('*')->as('total'))
    ->from('orders')
    ->groupBy('user_id');

Select::create()
    ->with('order_totals', $totals)
    ->select('user_id')
    ->from('order_totals')
    ->where(Expr::binary('total', Binary::Gt, 10));
// WITH `order_totals` AS (SELECT ...) SELECT `user_id` FROM `order_totals` WHERE ...
```

Multiple `with()` calls produce a comma-separated `WITH` list. Pass an explicit column-name list as the third argument when you want to override the body's projection names: `->with('t', $query, ['a', 'b'])`. Each call stores a `Cte` (`Rak200\SqlBuilder\Dml\Cte`): the name, the optional column list and the body.

**Recursive** CTEs use `withRecursive()` and typically a `Set::union()` body combining base case + recursive step:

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

A single recursive CTE in the list promotes the whole `WITH` clause to `WITH RECURSIVE`.

[↑ Back to top](#)

## Window functions (OVER)

```php
use Rak200\SqlBuilder\Common\Window;

$running = Expr::over(
    Expr::sum('amount'),
    Window::create()
        ->partitionBy('user_id')
        ->orderBy('paid_at')
        ->rows('BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW')
)->as('running_total');

Select::create()->select('user_id', $running)->from('payments');
```

See [Expressions — Window functions](expressions.md#window-functions-over) for the full `Window` API.

[↑ Back to top](#)

## Subqueries

Anywhere `string|Select` is accepted (`from()`, joins) you can pass a `Select`. For scalar subqueries in projections or predicates use `Expr::subquery()` or `Expr::exists()`.

```php
$activeIds = Select::create()->select('id')->from('users')
    ->where(Expr::binary('active', Binary::Eq, 1));

Select::create()
    ->select('order_id')
    ->from('orders')
    ->where(Expr::binary('user_id', Binary::In, Expr::subquery($activeIds)));
```

[↑ Back to top](#)

## Rendering

```php
$query = Select::create()->select('id')->from('users');

(string) $query;                                    // SELECT `id` FROM `users` — the default dialect
$query->toSql(new PostgresDialect());               // SELECT "id" FROM "users"
$query->prepare(new DefaultDialect());              // SELECT `id` FROM `users` — a PreparedStatement
```

[↑ Back to top](#)
