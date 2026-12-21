[← Docs index](README.md)

# SELECT

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
```

`Select::create()` returns a fluent builder. Every method returns `static` so you can chain freely. The builder is a thin state container — it does no rendering until you call `__toString()` or `toSql($dialect)`. `clone` gives an independent copy, its columns, joins, groups, orders and CTEs included, so one definition can grow into several queries.

## Contents

- [Projection](#projection)
- [DISTINCT ON](#distinct-on)
- [FROM](#from)
- [JOIN family](#join-family)
- [LATERAL joins](#lateral-joins)
- [WHERE](#where)
- [GROUP BY (with extensions)](#group-by-with-extensions)
- [HAVING](#having)
- [ORDER BY](#order-by)
- [LIMIT and OFFSET](#limit-and-offset)
- [Pagination](#pagination)
- [Locking rows](#locking-rows)
- [Common Table Expressions (WITH)](#common-table-expressions-with)
- [Window functions (OVER)](#window-functions-over)
- [Subqueries](#subqueries)
- [Conditional building](#conditional-building)
- [Resetting clauses](#resetting-clauses)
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

## DISTINCT ON

**`distinctOn()` keeps the first row of each group of rows that are equal on its expressions**:
`DISTINCT ON`, which only PostgreSQL has. The first row is the first in the ORDER BY, so the latest
order of each customer is:

```php
$latest = Select::create()
    ->distinctOn('customer_id')
    ->select('customer_id', 'id', 'created_at')
    ->from('orders')
    ->orderBy('customer_id')
    ->orderBy('created_at', Direction::DESC)
    ->orderBy('id');
// PostgreSQL: SELECT DISTINCT ON ("customer_id") "customer_id", "id", "created_at" FROM "orders" ORDER BY "customer_id" ASC, "created_at" DESC, "id" ASC
```

- **The ORDER BY starts with the DISTINCT ON expressions**, or PostgreSQL rejects the query with
  SQLSTATE `42P10`. PostgreSQL makes that check itself: it matches `o.customer_id` with
  `customer_id`, and a position with the column at it, so no comparison of the text could.
- **End the ORDER BY with a column that breaks ties**, as `id` does above; without one, a group
  whose first rows tie keeps any of them.
- **Each call appends, and a string is a column**; `resetDistinctOn()` drops the list. Beside
  `distinct()`, it renders alone: the rows it keeps are already distinct, and PostgreSQL rejects
  the two keywords together.

**MariaDB and SQLite have no `DISTINCT ON`**, and their dialects refuse it. Numbering the rows of
each group with `ROW_NUMBER()`, in the order the ORDER BY gives, and keeping the rows numbered 1 is
the form both run:

```php
$latest->toSql(new MariaDbDialect());
// UnsupportedFeatureException: MariaDB does not support DISTINCT ON; number the rows of each group with ROW_NUMBER() OVER (PARTITION BY the DISTINCT ON expressions ORDER BY the rest of the ORDER BY) in a derived table, and keep the rows numbered 1.

$numbered = Select::create()
    ->select('customer_id', 'id', 'created_at', Expr::over(
        Expr::func('ROW_NUMBER'),
        Window::create()->partitionBy('customer_id')->orderBy('created_at', Direction::DESC)->orderBy('id')
    )->as('n'))
    ->from('orders');
Select::create()->select('customer_id', 'id', 'created_at')->from($numbered, 'o')->where(Expr::eq('n', 1))->orderBy('customer_id');
// MariaDB: SELECT `customer_id`, `id`, `created_at` FROM (SELECT `customer_id`, `id`, `created_at`, ROW_NUMBER() OVER (PARTITION BY `customer_id` ORDER BY `created_at` DESC, `id` ASC) AS `n` FROM `orders`) AS `o` WHERE (`n` = 1) ORDER BY `customer_id` ASC
```

**PostgreSQL rejects a lock beside `DISTINCT ON`**, and its dialect refuses the pair. Selecting the
key of each row in a subquery, and locking the rows with those keys, holds only the rows kept:

```php
Select::create()->from('orders')->where(Expr::in('id', (clone $latest)->resetSelect()->select('id')))->forUpdate();
// PostgreSQL: SELECT * FROM "orders" WHERE ("id" IN (SELECT DISTINCT ON ("customer_id") "id" FROM "orders" ORDER BY "customer_id" ASC, "created_at" DESC, "id" ASC)) FOR UPDATE
```

**`seekAfter()` refuses a query with `DISTINCT ON`, and `distinctOn()` a query that seeks**, with
`LogicException`. The cursor filters the rows before `DISTINCT ON` keeps one of each group, so the
group a page ended on would come back on the next page with another of its rows. Seek in an outer
query instead, over the `DISTINCT ON` query as a derived table:

```php
Select::create()->from($latest, 'l')->orderBy('customer_id')->limit(20)->seekAfter(['customer_id' => 10]);
// PostgreSQL: SELECT * FROM (SELECT DISTINCT ON ("customer_id") "customer_id", "id", "created_at" FROM "orders" ORDER BY "customer_id" ASC, "created_at" DESC, "id" ASC) AS "l" WHERE ("customer_id" > 10) ORDER BY "customer_id" ASC LIMIT 20
```

`toCount()` counts the groups: its copy keeps the `DISTINCT ON` and drops the ORDER BY, which only
chooses the row each group keeps.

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

A set operation goes there as well, and in a join: `from(Set::create($a)->union($b), 'u')` ([A set as a relation](set-operations.md#a-set-as-a-relation)).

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

Successive `having()` calls AND-compose, and `orHaving()` OR-composes, as `orWhere()` does:

```php
Select::create()
    ->select('region')
    ->from('sales')
    ->groupBy('region')
    ->having(Expr::gt(Expr::count(), 10))
    ->orHaving(Expr::gt(Expr::sum('amount'), 1000));
// ... HAVING ((COUNT(*) > 10) OR (SUM(`amount`) > 1000))
```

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

## Pagination

One definition gives a page of its rows, the count of all of them, and whether there are any:

```php
$posts = Select::create()
    ->select('id', 'title')
    ->from('posts')
    ->where(Expr::eq('published', true))
    ->orderBy('created_at', Direction::DESC);

$posts->page(3, perPage: 20);
// ... ORDER BY `created_at` DESC LIMIT 20 OFFSET 40
$posts->toCount();
// SELECT COUNT(*) AS `COUNT` FROM (SELECT `id`, `title` FROM `posts` WHERE (`published` = TRUE)) AS `counted`
$posts->toExists();
// SELECT EXISTS (SELECT `id`, `title` FROM `posts` WHERE (`published` = TRUE)) AS `EXISTS`
```

`page()` sets the LIMIT and the OFFSET of a page counted from 1. It refuses a page or a page size below 1, and a page that would start past the largest offset an integer holds, with `InvalidArgumentException`.

`toCount()` and `toExists()` each return a new `Select`, over a copy of the query without its ORDER BY, LIMIT, OFFSET and [lock](#locking-rows): the rows every page together holds. Later changes to the query leave them alone.

- **The count reads the query as a derived table**, so a `GROUP BY` counts its groups and a `DISTINCT` its distinct rows.
- **A query that selects `*` is counted over `SELECT 1`**, unless it is DISTINCT. MariaDB refuses a derived table with two columns of one name, which `*` over a join gives. It refuses one that selects two columns of one name by hand too, so give one of them an alias.
- **`toExists()` returns a boolean on PostgreSQL**, and `1` or `0` on MariaDB and SQLite, which `(bool)` reads alike.

A `Set` takes all three, from the same trait, `Rak200\SqlBuilder\Dml\Pageable` ([Set operations](set-operations.md#order-by--limit--offset-on-the-combined-result)).

### Keyset pagination — `seekAfter()`

An OFFSET makes the database read and discard every row before the page, so deep pages grow slow, and a row added or removed meanwhile shifts every page after it. `seekAfter()` starts a page after the last row of the page before. It takes that row's value of each column the ORDER BY sorts on, keyed by the column and in the same order:

```php
$feed = Select::create()
    ->select('id', 'title')
    ->from('posts')
    ->orderBy('created_at', Direction::DESC)
    ->orderBy('id', Direction::DESC)
    ->limit(20);

$feed->seekAfter(['created_at' => '2026-12-01 10:00:00', 'id' => 4512]);
// ... WHERE ((`created_at`, `id`) < ('2026-12-01 10:00:00', 4512)) ORDER BY `created_at` DESC, `id` DESC LIMIT 20
```

Columns that all sort one way compare as two [row values](expressions.md#row-values): `>` when they ascend, `<` when they descend. A row comparison has a single direction, so columns sorted both ways compare one by one:

```php
Select::create()->from('posts')->orderBy('score', Direction::DESC)->orderBy('id')->seekAfter(['score' => 90, 'id' => 7]);
// ... WHERE ((`score` < 90) OR ((`score` = 90) AND (`id` > 7))) ORDER BY `score` DESC, `id` ASC
```

It reads the ORDER BY as it stands, so it comes after `orderBy()`. Every value binds under `prepare()`, and the condition AND-composes with the WHERE.

The columns should be NOT NULL, as no comparison matches a NULL. They should also be unique together, which ending with the primary key gives, or the rows that tie with the cursor's row are skipped.

It refuses the following with `InvalidArgumentException`:

- a cursor whose keys are not the ORDER BY's columns, in its order;
- a null value;
- an ORDER BY term that sorts on an expression or places NULLs.

A query with no ORDER BY throws `LogicException`. So a cursor decoded from a request can name no column the ORDER BY does not sort on, and its values bind.

[↑ Back to top](#)

## Locking rows

**`forUpdate()` locks each row the query reads until the transaction ends**, so that no other
transaction updates, deletes or locks it. **`forShare()` takes a lock other readers share**: they
read and share-lock the rows, and none updates or deletes them. Outside a transaction, a lock ends
with its statement.

A queue of jobs, which several workers read at once, each taking rows no other has taken:

```php
$claim = Select::create()
    ->select('id')
    ->from('jobs')
    ->where(Expr::isNull('taken_at'))
    ->orderBy('id')
    ->limit(10)
    ->forUpdate()
    ->skipLocked();
// SELECT `id` FROM `jobs` WHERE (`taken_at` IS NULL) ORDER BY `id` ASC LIMIT 10 FOR UPDATE SKIP LOCKED
// MariaDB: UnsupportedFeatureException: MariaDB supports SKIP LOCKED from 10.6, and this dialect has no version; give it the server's, or build it with Dialect::fromPdo().
$claim->toSql(new MariaDbDialect('10.6'));
// SELECT `id` FROM `jobs` WHERE (`taken_at` IS NULL) ORDER BY `id` ASC LIMIT 10 FOR UPDATE SKIP LOCKED
```

- **`skipLocked()` leaves out each row another transaction holds**, rather than wait for it to end:
  `SKIP LOCKED`, which MariaDB has from 10.6. **`noWait()` fails at once instead**: `NOWAIT`, with
  the engine's lock error, SQLSTATE `55P03` on PostgreSQL and error 1205 on MariaDB. Each replaces
  the other, and both refuse a query that takes no lock, with `LogicException`.
- **Each `forUpdate()` or `forShare()` replaces the lock before it**, its tables and its
  `noWait()` or `skipLocked()` included, and `resetLock()` drops it.
- **The lock goes after LIMIT and OFFSET**, the one place MariaDB takes it, and a place PostgreSQL
  takes it too.

**Naming tables locks only their rows**: `FOR UPDATE OF`, which only PostgreSQL has. Each is named
as the FROM clause names it, by its alias where it has one; a name that is empty or carries a schema
is refused with `InvalidArgumentException`, as PostgreSQL rejects a qualified one. A lock on the
nullable side of an outer join is one PostgreSQL rejects, so name the other side:

```php
Select::create()
    ->select('j.id')
    ->from('jobs', 'j')
    ->leftJoin('users', 'u', Expr::eq('u.id', Expr::ref('j.user_id')))
    ->forUpdate('j');
// PostgreSQL: SELECT "j"."id" FROM "jobs" AS "j" LEFT JOIN "users" AS "u" ON ("u"."id" = "j"."user_id") FOR UPDATE OF "j"
```

**PostgreSQL locks no row of a result whose rows stand for groups of rows.** Its dialect refuses a
lock on a query with GROUP BY, HAVING or DISTINCT, and on an operand of a UNION, INTERSECT or
EXCEPT. A derived table that takes the lock is the form PostgreSQL runs, grouped or combined in the
outer query:

```php
Select::create()->select('status')->from('jobs')->groupBy('status')->forUpdate();
// PostgreSQL: UnsupportedFeatureException: PostgreSQL does not support a lock on a query with GROUP BY, whose rows are not rows of a table; lock the rows in a derived table, and apply the GROUP BY in the outer query.
Select::create()
    ->select('d.status', Expr::count())
    ->from(Select::create()->select('status')->from('jobs')->forUpdate(), 'd')
    ->groupBy('d.status');
// PostgreSQL: SELECT "d"."status", COUNT(*) AS "COUNT" FROM (SELECT "status" FROM "jobs" FOR UPDATE) AS "d" GROUP BY "d"."status"
```

The refusal reads the query's own clauses. PostgreSQL also rejects a lock beside an aggregate or a
window function, on the nullable side of an outer join, and over a derived table that groups or is a
set operation, and its error names each: a function's name does not say whether it aggregates, so
no dialect can see all of them. MariaDB runs a lock in every one of these places.

**MariaDB writes a share lock `LOCK IN SHARE MODE`**, as it parses no `FOR SHARE`, and has no
`OF`. **SQLite has no row locks**, and its dialect refuses every lock: a transaction that writes
locks the whole database, and one begun with `BEGIN IMMEDIATE` takes that lock before its first
read. The [feature table](dialects.md#vendor-specific-feature-gates) gives each answer.

The clause is the query's `$lock`, a `Rak200\SqlBuilder\Dml\Lock`, or null: its `strength`, a
`Strength` from `Rak200\SqlBuilder\Common\Enum\Lock`, `Update` or `Share`; its `tables`; and its
`wait`, a `WaitPolicy`, `Block`, `NoWait` or `SkipLocked`. A `Lock` does not change:
`$lock->waiting(WaitPolicy::NoWait)` returns a copy with another policy, which is what `noWait()`
and `skipLocked()` give the query. `toCount()` and `toExists()` leave the lock out, as neither
result is a row to update.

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

Anywhere `string|Select` is accepted (`from()`, joins) you can pass a `Select`, or a `Set`. For scalar subqueries in projections or predicates use `Expr::subquery()` or `Expr::exists()`, which take a `Set` too.

```php
$activeIds = Select::create()->select('id')->from('users')
    ->where(Expr::binary('active', Binary::Eq, 1));

Select::create()
    ->select('order_id')
    ->from('orders')
    ->where(Expr::binary('user_id', Binary::In, Expr::subquery($activeIds)));
```

[↑ Back to top](#)

## Conditional building

`when()` runs a step on the builder where a condition holds, and `unless()` where it does not, and
each takes a second step for the other case. `tap()` runs a step whatever the case, such as a filter
the application applies to many statements. None of them breaks the chain:

```php
// What the user searched for, '' for nothing:
$term = 'ann';
$onlyActive = fn (Select $q) => $q->where(Expr::eq('active', true));

Select::create()
    ->from('users')
    ->when($term !== '', fn (Select $q) => $q->where(Expr::contains('name', $term)))
    ->unless($term !== '', fn (Select $q) => $q->orderBy('name'))
    ->tap($onlyActive);
// ... WHERE ((`name` LIKE '%ann%' ESCAPE '!') AND (`active` = TRUE))
```

A step gets the builder and builds on it, and returns that builder, as every builder method does, or
nothing. A builder changes in place, so a step that returned a copy or a new builder would lose what
it built, and is refused:

```php
Select::create()->from('users')->when(true, fn (Select $q) => (clone $q)->limit(1));
// LogicException: The step given to when() returned Rak200\SqlBuilder\Dml\Select, which is not the builder it was given: ...
```

The condition is a `bool`, so that what PHP reads as false, such as `'0'`, is not taken for one by
accident. Every builder takes the three, from the trait `Rak200\SqlBuilder\Common\Composable`:
`Select`, `Insert`, `Update`, `Delete`, `Merge` and `Set`.

A list of filters may start empty, because an `Expr::and()` of no terms is the condition that holds
for every row ([Logical composition](expressions.md#logical-composition)):

```php
// A request with no filter leaves the list empty:
$filters = [];
Select::create()->from('users')->where(Expr::and(...$filters));
// SELECT * FROM `users` WHERE (1 = 1)
```

[↑ Back to top](#)

## Resetting clauses

Each clause a method fills has a reset that empties it again: `resetSelect()`,
`resetDistinctOn()`, `resetWhere()`, `resetGroupBy()`, `resetHaving()`, `resetOrderBy()`,
`resetLimit()`, `resetOffset()` and `resetLock()`. With `clone`, one definition gives a page of rows
and another projection of all of them:

```php
$base = Select::create()
    ->select('id', 'name')
    ->from('users')
    ->where(Expr::eq('active', true))
    ->orderBy('name')
    ->limit(20)
    ->offset(40);
$emails = (clone $base)->resetSelect()->select('email')->resetLimit()->resetOffset();
// SELECT `email` FROM `users` WHERE (`active` = TRUE) ORDER BY `name` ASC
$base;
// SELECT `id`, `name` FROM `users` WHERE (`active` = TRUE) ORDER BY `name` ASC LIMIT 20 OFFSET 40
```

To count the rows a query pages through, `toCount()` is shorter, and keeps a `GROUP BY` or a
`DISTINCT` right ([Pagination](#pagination)).

With no `select()` after `resetSelect()`, the statement selects `*`. A reset changes the builder in
place, as every method does, so reset a copy to keep the original.

[↑ Back to top](#)

## Rendering

```php
$query = Select::create()->select('id')->from('users');

(string) $query;                                    // SELECT `id` FROM `users` — the default dialect
$query->toSql(new PostgresDialect());               // SELECT "id" FROM "users"
$query->prepare(new DefaultDialect());              // SELECT `id` FROM `users` — a PreparedStatement
```

[↑ Back to top](#)
