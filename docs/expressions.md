[← Docs index](README.md)

# Expressions

`Expr` is the abstract factory used everywhere — it produces the typed expression objects that builders accept as arguments. All expressions implement `ExpressionInterface` (which extends native `\Stringable`), so any expression can be rendered standalone or composed into a larger statement.

```php
use Rak200\SqlBuilder\Common\Enum\Operator\Unary;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dml\Select;
```

## Contents

- [Column references](#column-references)
- [Literals and raw SQL](#literals-and-raw-sql)
- [Binary operators (predicates and arithmetic)](#binary-operators-predicates-and-arithmetic)
- [Value predicates](#value-predicates)
- [Row values](#row-values)
- [Searching text](#searching-text)
- [Logical composition](#logical-composition)
- [Arithmetic chains](#arithmetic-chains)
- [Function calls and aggregates](#function-calls-and-aggregates)
- [Portable functions](#portable-functions)
- [CASE WHEN](#case-when)
- [Subqueries and EXISTS](#subqueries-and-exists)
- [Window functions (OVER)](#window-functions-over)
- [GROUP BY extensions](#group-by-extensions)
- [UUID wrappers](#uuid-wrappers)
- [The incoming row of an upsert](#the-incoming-row-of-an-upsert)
- [Prepared-statement parameters](#prepared-statement-parameters)
- [Aliasing](#aliasing)

[↑ Back to top](#)

## Column references

Two distinct factories — same name, different purpose:

| Factory | Returns | Use for |
|---------|---------|---------|
| `Expr::col($name, ?$alias)` | `Expression\Column` | SELECT-list projections (supports aliases) |
| `Expr::ref($name)` | `Reference\Column` | column references inside conditions, ORDER BY, GROUP BY, JOIN ON |
| `Expr::identifier($name)` | `Reference\Identifier` | bare names in `USING (...)` (rejects dots) |

In the first two a dot separates a schema, a table and a column, and `\.` is [a dot that is part of a name](names.md).

```php
Expr::col('email', 'contact_email');  // `email` AS `contact_email` — in SELECT
Expr::ref('u.id');                     // `u`.`id` — in WHERE and JOIN
Expr::identifier('account_id');        // `account_id` — in USING
```

The split is intentional: SELECT projections may have aliases (`AS`), but a column reference inside `WHERE a = b` cannot — using `col()` everywhere would emit alias syntax in places where the SQL parser would reject it.

`Expression\Column::fromArray()` turns a map into projections for `select()`. An integer key gives a bare column, and a string key pairs a column with its alias: the key is the column, or the alias when you pass `aliasIsKey: true`.

```php
use Rak200\SqlBuilder\Common\Expression\Column;

Select::create()->select(...Column::fromArray(['id', 'u.name' => 'user_name']))->from('users', 'u');
// SELECT `id`, `u`.`name` AS `user_name` FROM `users` AS `u`
```

[↑ Back to top](#)

## Literals and raw SQL

```php
Expr::val(42);          // 42
Expr::val(2.0);         // 2.0
Expr::val('hello');     // 'hello'
Expr::val(null);        // NULL
Expr::val(true);        // TRUE
Expr::val(new DateTimeImmutable('2026-12-16 10:00:00')); // '2026-12-16 10:00:00'
Expr::raw('NOW()');     // NOW() — verbatim, with no quoting
Expr::raw('CURRENT_TIMESTAMP - INTERVAL 1 DAY');
```

`val()` runs the value through the dialect's `quoteValue()` — string escaping differs between MariaDB (backslash-escapes) and Postgres and SQLite (standard-conforming), and SQLite writes a boolean as `1` or `0`. A float keeps a decimal point or an exponent, so `7 / 2.0` divides as decimals on every engine, and every digit it needs to read back as itself: `0.1 + 0.2` renders as `0.30000000000000004`. `INF` and `NAN` are refused. A backed enum is written as its value, and a date and time as `Y-m-d H:i:s` in its own time zone, with its microseconds when it has any, and on PostgreSQL its UTC offset after them ([what a placeholder carries](prepared-statements.md#what-a-placeholder-carries)). `raw()` is the escape hatch when no factory exists for what you need.

> ⚠️ **Never interpolate user input into `raw()`** — that's a SQL injection vulnerability. Pass it as a value of `Expr::sql()`, below, or as a [parameter](#prepared-statement-parameters), instead.

`Expr::sql()` is the escape hatch that takes values. Each `?` in its template takes the next positional value and each `{name}` the value given under that name. A value binds under `prepare()` and is quoted inline, a string included; an expression is used as it is, and a `Select` or a `Set` becomes a subquery:

```php
Expr::sql('ts_rank(doc, plainto_tsquery(?)) > ?', 'cat', 0.1);
// sql: ts_rank(doc, plainto_tsquery(?)) > ?
// parameters: ['cat', 0.1]
Expr::sql('{col} @> {val}::jsonb', col: Expr::ref('tags'), val: '["a"]');
// PostgreSQL: "tags" @> '["a"]'::jsonb
Expr::sql('tags ?? ?', 'a');              // sql: tags ?? ?
// PostgreSQL: tags ? 'a'
Expr::sql("REPLACE(?, '?', '!')", 'a?');  // sql: REPLACE(?, '?', '!')
```

- **`??` is a literal question mark**, which PostgreSQL's jsonb operators `?`, `?|` and `?&` need. Under `prepare()` it stays `??`, which PDO passes to the engine as one `?`, where it would take a lone one for a placeholder. Inline it is written `?`, as the engine reads it, so that rendering is for reading: PDO would take that `?` for a placeholder too.
- **A placeholder is read where PDO reads its own**: outside `'…'`, `"…"`, `` `…` ``, a PostgreSQL dollar quote and a `--` or `/* */` comment, whose `?`, `??` and `{name}` stay text. A line comment that runs to the end of the template is ended there with a newline, so that it cannot take in what the statement writes after the fragment, such as its `WHERE`.
- **Quoted text cannot hold a backslash.** MariaDB reads one as an escape and PostgreSQL and SQLite do not, so where the text ends would depend on the engine. Pass such text as a value, which every engine reads alike.
- **Every placeholder needs its value, and every value its placeholder.** A template that does not match its values is refused, and so is one with a quote or a comment that is never closed.
- **The fragment is written as it is**, with no parentheses around it, as `raw()` is. Its template is SQL, so the warning above holds for it too: user input goes in its values.

[↑ Back to top](#)

## Binary operators (predicates and arithmetic)

```php
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Operator\Math;

Expr::binary('age', Binary::Ge, 18);                       // (`age` >= 18)
Expr::binary('status', Binary::Ne, Expr::val('banned'));  // (`status` <> 'banned')
Expr::binary('email', Binary::Like, Expr::val('%@example.com')); // (`email` LIKE '%@example.com')

// Null-safe comparisons (IS [NOT] DISTINCT FROM on Postgres/default,
// <=> / NOT (<=>) on MariaDB, IS / IS NOT on SQLite)
Expr::binary('a', Binary::NullSafeEq, null);                // (`a` IS NOT DISTINCT FROM NULL)

// Arithmetic with the dedicated Math operator
Expr::binary('price', Math::Mul, 1.1);                      // (`price` * 1.1)
```

Available `Binary` cases: `Eq`, `Ne`, `Gt`, `Lt`, `Ge`, `Le`, `Like`, `NotLike`, `In`, `NotIn`, `Is`, `IsNot`, `NullSafeEq`, `NullSafeNe`, `And`, `Or`, `Between`, `NotBetween`, `Regexp`.

Available `Math` cases: `Add`, `Sub`, `Mul`, `Div`, `Mod`.

Three operators shape their right operand, inline and under `prepare()` alike:

- `Is` and `IsNot` write `null`, `true` and `false` as the keywords `NULL`, `TRUE` and `FALSE`, never as a placeholder, which MariaDB and PostgreSQL reject. Any other operand renders as usual: SQLite compares any two values with `IS`.
- `In` and `NotIn` take a PHP array as a list of values, one placeholder per item: `Expr::binary('id', Binary::In, [1, 2])` renders `` (`id` IN (?, ?)) ``.
- `Between` and `NotBetween` take their bounds as `Expr::and($low, $high)`: `` (`x` BETWEEN ? AND ?) ``.

A plain string on the right is still a column here. The [value predicates](#value-predicates) take a value instead.

`Regexp` renders `REGEXP` on MariaDB, SQLite and the default dialect, and `~` on PostgreSQL, which has no `REGEXP`. The match is not the same everywhere: `~` is case-sensitive, MariaDB's `REGEXP` follows the collation, which is case-insensitive by default, and SQLite runs `REGEXP` only where the application registers a `regexp()` function. [`Expr::regexp()`](#searching-text) matches the same way on MariaDB and PostgreSQL.

[↑ Back to top](#)

## Value predicates

`Expr::binary()` reads a plain string on either side as a column, so request data that happens to name a column compares that column with itself. The value predicates take a column, or any expression, first and a **value** second, and the value is always a value: bound under `prepare()`, quoted inline, a string included. Rendered with `prepare()`:

```php
Expr::eq('email', 'a@example.com');        // sql: (`email` = ?)
Expr::ne('status', 'banned');              // sql: (`status` <> ?)
Expr::lt('age', 18);                       // sql: (`age` < ?) — and le(), gt(), ge()
Expr::like('name', 'A%');                  // sql: (`name` LIKE ?) — and notLike()
Expr::in('id', [1, 2, 3]);                 // sql: (`id` IN (?, ?, ?)) — one placeholder per item
Expr::notIn('role', ['guest']);            // sql: (`role` NOT IN (?))
Expr::in('id', Select::create()->select('user_id')->from('orders')); // sql: (`id` IN (SELECT …))
Expr::between('age', 18, 65);              // sql: (`age` BETWEEN ? AND ?) — and notBetween()
Expr::isNull('deleted_at');                // sql: (`deleted_at` IS NULL) — never IS ?
Expr::isNotNull('verified_at');            // sql: (`verified_at` IS NOT NULL)
Expr::eqColumn('o.user_id', 'u.id');       // sql: (`o`.`user_id` = `u`.`id`) — both sides columns
```

- **An expression on the value side is used as it is.** `Expr::eq('a', Expr::ref('b'))` compares two columns, `Expr::eq('id', Expr::param('id'))` keeps a key to rebind, and a `Select` or a `Set` becomes a subquery.
- **`eq()` and `ne()` with `null`** render `IS NULL` and `IS NOT NULL`, the comparisons that can match: `= NULL` matches no row.
- **An empty list** renders `(1 = 0)` for `in()`, which matches no row, and `(1 = 1)` for `notIn()`, which matches every row. MariaDB and PostgreSQL reject `IN ()`; only SQLite parses it.
- **An array is a list only on the right of `IN` and `NOT IN`.** Anywhere else it is refused, bound or inline, since no placeholder can carry one.

**`Expr::equals()` matches each column of a map with its value** and joins the predicates with `AND`: a list goes to `in()`, `null` to `isNull()`, and any other value to `eq()`, so every value is a value here too. The keys are names, which a request may not choose ([Security](security.md#names)). An empty map has no predicate to render and is refused; [`whereEquals()`](select.md#where) adds the same predicate to a statement, and reads an empty map as no filter on a SELECT.

```php
Expr::equals(['status' => 'open', 'role' => ['admin', 'editor'], 'deleted_at' => null]);
// sql: (((`status` = ?) AND (`role` IN (?, ?))) AND (`deleted_at` IS NULL))
// parameters: ['open', 'admin', 'editor']
```

[↑ Back to top](#)

## Row values

`Expr::row()` builds a row value, `(a, b)`, which compares with another row item by item, in order. Its items are read as a function's arguments are: a string is a column and anything else a value, so a string value goes through `Expr::val()`:

```php
Expr::gt(Expr::row('created_at', 'id'), Expr::row(Expr::val('2026-12-01'), 4512));
// ((`created_at`, `id`) > ('2026-12-01', 4512))
Expr::in(Expr::row('country', 'city'), [Expr::row(Expr::val('BR'), Expr::val('Recife')), Expr::row(Expr::val('PT'), Expr::val('Porto'))]);
// ((`country`, `city`) IN (('BR', 'Recife'), ('PT', 'Porto')))
```

PostgreSQL, MariaDB and SQLite compare two rows of one length with `=`, `<>`, `<`, `<=`, `>` and `>=`, and test a row against a list of rows with `IN`. A row of no items is refused. [`seekAfter()`](select.md#keyset-pagination--seekafter) builds its keyset condition from two rows.

[↑ Back to top](#)

## Searching text

A value bound to `LIKE` is still a pattern, so a `%` or `_` in text a user typed is a wildcard there.
The search helpers take text and match it as it was typed: they escape its `%`, `_` and `!` with
`!`, the escape character they name, and the text binds as one value under `prepare()`:

```php
Expr::contains('name', '50%_off');        // sql: (`name` LIKE ? ESCAPE '!')
// parameters: ['%50!%!_off%']
Expr::startsWith('sku', 'A_1');           // parameters: ['A!_1%']
Expr::endsWith('email', '@example.com');  // parameters: ['%@example.com']
```

**With `caseInsensitive: true`, the match ignores case on every dialect.** PostgreSQL writes
`ILIKE`, and the other dialects lower both sides. `Expr::ilike()` does the same for a pattern of the
application's own, whose wildcards stay wildcards:

```php
Expr::contains('name', 'ann', caseInsensitive: true);
// default, MariaDB, SQLite: (LOWER(`name`) LIKE LOWER('%ann%') ESCAPE '!')
// PostgreSQL: ("name" ILIKE '%ann%' ESCAPE '!')
Expr::ilike('name', 'a_n%');              // PostgreSQL: ("name" ILIKE 'a_n%')
```

Without it, a match is as case-sensitive as the engine's `LIKE`: PostgreSQL's is, MariaDB's follows
the column's collation, which ignores case by default, and SQLite's ignores the case of ASCII
letters only. SQLite's `LOWER()` changes ASCII letters only too, so on SQLite `caseInsensitive` does
not match `É` with `é`. On MariaDB, a column whose collation ignores case matches regardless of case
without the option, and its index still serves `startsWith()`, which `LOWER()` prevents.

**`Expr::regexp()` matches a regular expression case-sensitively on MariaDB and PostgreSQL alike.**
MariaDB's `REGEXP` would otherwise follow the collation, so the pattern goes behind `(?-i)`, a flag
MariaDB reads at the start of a pattern, and behind `(?i)` to ignore case, which PostgreSQL spells
`~*`:

```php
Expr::regexp('sku', '^A[0-9]+$');
// MariaDB: (`sku` REGEXP CONCAT('(?-i)', '^A[0-9]+$'))
// PostgreSQL: ("sku" ~ '^A[0-9]+$')
Expr::regexp('sku', '^a', caseInsensitive: true);
// MariaDB: (`sku` REGEXP CONCAT('(?i)', '^a'))
// PostgreSQL: ("sku" ~* '^a')
// SQLite: UnsupportedFeatureException: SQLite does not support a regexp() that ignores case: ...
```

SQLite's `REGEXP` calls the `regexp()` function the application registers, with the pattern first,
so the pattern reads as that function reads it, and SQLite refuses `caseInsensitive`: write that
function's own flag in the pattern instead. All five helpers take an expression for the column, and
`ilike()` and `regexp()` an expression for the pattern, as the value predicates do.

[↑ Back to top](#)

## Logical composition

```php
$a = Expr::eq('active', 1);
$b = Expr::isNull('deleted_at');
$c = Expr::gt('age', 17);

Expr::and($a, $b, $c);   // (((`active` = 1) AND (`deleted_at` IS NULL)) AND (`age` > 17))
Expr::or($a, $b);        // ((`active` = 1) OR (`deleted_at` IS NULL))
Expr::not($a);           // NOT ((`active` = 1))
```

`and()` / `or()` are left-associative and accept any number of operands. Anything implementing `ExpressionInterface` works.

With no operands, `and()` is the condition that holds for every row and `or()` the one that holds for none, a `Common\Expression\Truth` rendered `(1 = 1)` or `(1 = 0)`, as an empty `in()` list is. So a list of filters may start empty. Such a condition drops out where it changes nothing, an empty `and()` from an AND and an empty `or()` from an OR, and stands for the whole where it settles it. SQL's own logic agrees, `NULL` included: `x AND TRUE` is `x` and `x OR TRUE` is `TRUE` whatever `x` is.

```php
$active = Expr::eq('active', 1);
$adult = Expr::gt('age', 17);

Expr::and();                             // (1 = 1)
Expr::or();                              // (1 = 0)
Expr::and(Expr::and(), $active);         // (`active` = 1)
Expr::or($active, Expr::and());          // (1 = 1)
Expr::and($active, Expr::or(), $adult);  // (1 = 0)
```

An [UPDATE](update.md#where-composition) or a [DELETE](delete.md#where-composition) refuses a condition that holds for every row, and a [MERGE](merge.md#validation) refuses one as its `on()`.

`not()` is one case of `Expr::unary()`, which applies any `Unary` operator (`Rak200\SqlBuilder\Common\Enum\Operator\Unary`) to one operand and returns an `Expression\Unary`. The cases are `Not`, `Exists`, `All`, `Any`, `Some`, `Minus`, `Plus`, `BitwiseNot` and `Distinct`. The SQLite dialect refuses `All`, `Any` and `Some`, which SQLite has no form of: compare with a subquery that selects a `MIN()` or a `MAX()` instead.

```php
Expr::unary(Unary::Minus, Expr::ref('balance'));   // - (`balance`)
```

[↑ Back to top](#)

## Arithmetic chains

Shortcuts that produce left-associative chains of `Math::*` binary expressions:

```php
Expr::add('a', 'b', 'c');     // ((`a` + `b`) + `c`)
Expr::sub(10, 'discount');    // (10 - `discount`)
Expr::mul('qty', 'price');    // (`qty` * `price`)
Expr::div('total', 'qty');    // (`total` / `qty`)
Expr::mod('id', 16);          // (`id` % 16)
```

[↑ Back to top](#)

## Function calls and aggregates

```php
Expr::func('COALESCE', Expr::ref('nickname'), Expr::val('guest'));
// COALESCE(`nickname`, 'guest')

Expr::func('UPPER', 'name');
// UPPER(`name`)

// Aggregates auto-alias to the function name (override with the second arg). The alias renders
// where the aggregate is projected, and not inside OVER, HAVING or another expression (see Aliasing):
Expr::count('*');                          // COUNT(*) AS `COUNT`
Expr::sum('amount');                       // SUM(`amount`) AS `SUM`
Expr::sum('amount', 'total_amount');       // SUM(`amount`) AS `total_amount`
Expr::avg('rating');                       // AVG(`rating`) AS `AVG`
Expr::max('price');                        // MAX(`price`) AS `MAX`
Expr::min('price');                        // MIN(`price`) AS `MIN`
```

Function arguments follow the standard normalisation: `ExpressionInterface` passes through, strings become column references, other scalars become literal values. Each call returns an `Expression\Func`, whose name is uppercased.

[↑ Back to top](#)

## Portable functions

**A function that each engine names or reads its own way has a factory of its own**, which every
dialect writes in its engine's form, as are the reads of a JSON document, which
[JSON documents](json.md) has. `Expr::func()` still writes any other function exactly as it is
named. The arguments normalise as `func()`'s do, so a string is a column and text goes through
`Expr::val()`:

```php
use Rak200\SqlBuilder\Common\Enum\CastType;
use Rak200\SqlBuilder\Common\Enum\DatePart;

Expr::concat('first_name', Expr::val(' '), 'last_name');
// default, SQLite: (`first_name` || ' ' || `last_name`)
// MariaDB: CONCAT(`first_name`, ' ', `last_name`)
// PostgreSQL: (CAST("first_name" AS TEXT) || ' ' || "last_name")
Expr::cast('price', CastType::Integer);
// default: CAST(`price` AS BIGINT)
// MariaDB: CAST(`price` AS SIGNED)
// SQLite: CAST(`price` AS INTEGER)
Expr::cast('created_at', CastType::Date);
// default, MariaDB: CAST(`created_at` AS DATE)
// SQLite: DATE(`created_at`)
Expr::random();
// default, PostgreSQL: RANDOM()
// MariaDB: RAND()
// SQLite: (ABS(RANDOM() % 9007199254740992) / 9007199254740992.0)
Expr::extract(DatePart::Month, 'created_at');
// default, MariaDB: EXTRACT(MONTH FROM `created_at`)
// SQLite: CAST(STRFTIME('%m', `created_at`) AS INTEGER)
Expr::dateAdd('created_at', 1, DatePart::Month);
// default: (`created_at` + 1 * INTERVAL '1' MONTH)
// MariaDB: DATE_ADD(`created_at`, INTERVAL 1 MONTH)
// SQLite: DATETIME(`created_at`, 1 || ' months', ...)
// parameters: [1]
```

`CastType` names six types, and each dialect writes each one as its engine's `CAST` takes it: MariaDB
rejects `BIGINT`, `DOUBLE PRECISION`, `TEXT` and `TIMESTAMP` there, and its dialect writes `SIGNED`,
`DOUBLE`, `CHAR` and `DATETIME`. There is no decimal type: without a precision, MariaDB casts to
`DECIMAL(10,0)`, so `1.239` gives `1` and a number of more digits is cut to `9999999999` without an
error, where PostgreSQL keeps every digit and SQLite gives a floating-point number. **SQLite has no date types**, and reads a `CAST` to `DATE` as a
number, the year, so its dialect converts to a date or a time with `DATE()`, `DATETIME()` and
`TIME()`. `concat()` gives NULL when any part is NULL, on every engine; a part that may be NULL goes
through `COALESCE()` to count as empty. `random()` gives a number from 0, inclusive, to 1, exclusive,
a new one for each row, which SQLite's dialect scales from the 64-bit integer SQLite's `RANDOM()`
gives. `extract()` gives the part as a whole number, the second included, which PostgreSQL would
give with its fraction.

**A move by months or years that would pass the end of a month lands on its last day**, as MariaDB
and PostgreSQL move a date: January 31, 2024 and one month is February 29. SQLite would carry the
extra days into March, so its dialect steps back over them. That gave MariaDB's and PostgreSQL's
answer for every day of five years, moved by up to 25 months or 3 years either way, on SQLite 3.40,
3.46 and 3.54. A negative amount moves the date back, and the amount can be an expression, such as a
column.

**`Expr::stringAgg()` joins the values of a group into one text**, with a separator between each
two. MariaDB and SQLite write it `GROUP_CONCAT()`, and it is aliased `STRING_AGG` unless it is given
an alias, as `count()` is aliased `COUNT`, so the column has one name on every engine. `orderBy()`
orders the values, each call appending, with a direction and a `NULLS` placement as
`Select::orderBy()` takes them:

```php
Select::create()
    ->select('user_id', Expr::stringAgg('tag', ', ', 'tags')->orderBy('tag'))
    ->from('posts')
    ->groupBy('user_id');
// default: SELECT `user_id`, STRING_AGG(`tag`, ', ' ORDER BY `tag` ASC) AS `tags` FROM `posts` GROUP BY `user_id`
// MariaDB: SELECT `user_id`, GROUP_CONCAT(`tag` ORDER BY `tag` ASC SEPARATOR ', ') AS `tags` FROM ...
// PostgreSQL: SELECT "user_id", STRING_AGG(CAST("tag" AS TEXT), ', ' ORDER BY "tag" ASC) AS "tags" FROM ...
// SQLite: SELECT `user_id`, GROUP_CONCAT(`tag`, ', ' ORDER BY `tag` ASC) AS `tags` FROM ...
```

The separator is always written as a literal, never bound, because MariaDB takes nothing else
there. PostgreSQL's `STRING_AGG()` takes only text, so its dialect casts the value to `TEXT`. NULL
values are skipped, and a group with no other value gives NULL. **SQLite takes an `ORDER BY` inside
an aggregate from 3.44**, and an older SQLite rejects the ordered form as a syntax error; the
unordered one runs from 3.39. MariaDB cuts the result at `group_concat_max_len`, 1 MiB by default,
with a warning and no error.

**An aggregate takes `filter()`**, which the `Filterable` trait gives `Func` and `StringAgg`, and
then aggregates only the rows that meet its condition. A second call ANDs its condition with the
first. MariaDB has no `FILTER`, so its dialect moves the condition into the argument, as a `CASE`
that gives NULL for a row it leaves out, which `COUNT`, `SUM`, `AVG`, `MIN`, `MAX` and
`stringAgg()` skip. Each then gives what its `FILTER` gives, 0 or NULL over no row. Any other
function might not skip that NULL, so MariaDB's dialect refuses a filter on it:

```php
Expr::count('*', 'paid')->filter(Expr::eq('status', 'paid'));
// default, SQLite: COUNT(*) FILTER (WHERE (`status` = 'paid')) AS `paid`
// MariaDB: COUNT(CASE WHEN (`status` = 'paid') THEN 1 END) AS `paid`
// PostgreSQL: COUNT(*) FILTER (WHERE ("status" = 'paid')) AS "paid"
// parameters: ['paid']
Expr::sum('amount', 'refunded')->filter(Expr::eq('kind', 'refund'));
// MariaDB: SUM(CASE WHEN (`kind` = 'refund') THEN `amount` END) AS `refunded`
Expr::func('JSON_ARRAYAGG', 'tag')->filter(Expr::eq('kind', 'note'));
// MariaDB: UnsupportedFeatureException: MariaDB does not support FILTER; ...
```

**The SQL is portable; what each engine makes of the value it is given is its own.** Measured on
MariaDB 12.3 and 13.1, PostgreSQL 18 and 19 and SQLite 3.40, 3.46 and 3.54:

| Case | MariaDB | PostgreSQL | SQLite |
|------|---------|------------|--------|
| `cast()` of `3.7` and `-3.5` to `Integer` | `4` and `-4` | `4` and `-4` | `3` and `-3` |
| `cast()` of the text `'12abc'` to `Integer` | `12` | an error | `12` |
| `cast()` of the text `'2024-02-30'` to `Date` | NULL | an error | `'2024-03-01'` |
| `cast()` of a value with a fraction of a second to `DateTime` or `Time` | the fraction dropped | the fraction kept | the fraction dropped |
| `extract()` or `dateAdd()` of a date given as text, inline or bound | runs | an error, until it is cast | runs |
| `extract()` of the hour of a `DATE` | `0` | an error | `0` |
| `dateAdd()` of days, months or years to a `DATE` | a `DATE` | a timestamp | the text of a date and time |

A date given as text is therefore cast first, with `Expr::cast($date, CastType::Date)`, which every
engine reads. MariaDB and PostgreSQL round a number to an integer, a decimal half away from zero and
a double half to even, where SQLite truncates. PostgreSQL's `EXTRACT()` gives a `numeric`, which PDO
returns as a string.

[↑ Back to top](#)

## CASE WHEN

Both standard forms are supported, and `Expr::case()` returns an `Expression\CaseWhen` for either.

**Searched** form (each `when()` is a predicate):

```php
Expr::case()
    ->when(Expr::binary('amount', Binary::Gt, 100), Expr::val('high'))
    ->when(Expr::binary('amount', Binary::Gt, 10),  Expr::val('medium'))
    ->else(Expr::val('low'))
    ->as('bucket');
// CASE WHEN (`amount` > 100) THEN 'high' WHEN (`amount` > 10) THEN 'medium' ELSE 'low' END AS `bucket`
```

**Simple** form (subject compared against each `when()` value; scalars auto-wrap):

```php
Expr::case('status')
    ->when('active', 1)
    ->when('inactive', 0)
    ->else(-1);
// CASE `status` WHEN 'active' THEN 1 WHEN 'inactive' THEN 0 ELSE -1 END
```

[↑ Back to top](#)

## Subqueries and EXISTS

```php
$subquery = Select::create()->select('id')->from('orders')
    ->where(Expr::binary('user_id', Binary::Eq, Expr::ref('u.id')));

Expr::exists($subquery);
// EXISTS (SELECT `id` FROM `orders` WHERE (`user_id` = `u`.`id`))

Expr::subquery($subquery, 'orders_sq');
// (SELECT `id` FROM `orders` WHERE (`user_id` = `u`.`id`)) AS `orders_sq`
```

`exists()` is shorthand for wrapping the subquery in `EXISTS (...)`; `subquery()` is for using a SELECT as a scalar or table reference. `exists()` returns an `Expression\Exists`: the `Exists` case of `Expression\Unary`, applied to an `Expression\Subquery`.

[↑ Back to top](#)

## Window functions (OVER)

```php
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

$running = Expr::over(
    Expr::sum('amount'),
    Window::create()
        ->partitionBy('user_id')
        ->orderBy('paid_at')
        ->rows('BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW')
)->as('running_total');

Select::create()->select('user_id', $running)->from('payments');
```

`Window` exposes `partitionBy()`, `orderBy()`, plus `rows()` / `range()` / `groups()` shorthands. `frame()` lets you set any standards-compliant frame clause verbatim.

**MariaDB has no `GROUPS` frame**, which counts in groups of rows that sort alike, and its dialects refuse `groups()`. Numbering the groups with `DENSE_RANK()` in a derived table, and using `range()` over that number, frames the same rows there:

```php
// Each payment beside the sum of its day and of the last day before it with a payment
$days = Window::create()->orderBy('paid_on');

$payments = Select::create()
    ->select('paid_on', Expr::over(Expr::sum('amount'), $days->groups('BETWEEN 1 PRECEDING AND CURRENT ROW'))->as('two_days'))
    ->from('payments');

$payments->toSql(new PostgresDialect());
// SELECT "paid_on", SUM("amount") OVER (ORDER BY "paid_on" ASC GROUPS BETWEEN 1 PRECEDING AND CURRENT ROW) AS "two_days" FROM "payments"

$payments->toSql(new MariaDbDialect());
// UnsupportedFeatureException: MariaDB does not support GROUPS frames; number the groups with DENSE_RANK() over the same PARTITION BY and ORDER BY in a derived table, and use range() over that number.

$numbered = Select::create()
    ->select('paid_on', 'amount', Expr::over(Expr::func('DENSE_RANK'), Window::create()->orderBy('paid_on'))->as('day'))
    ->from('payments');
Select::create()
    ->select('paid_on', Expr::over(Expr::sum('amount'), Window::create()->orderBy('day')->range('BETWEEN 1 PRECEDING AND CURRENT ROW'))->as('two_days'))
    ->from($numbered, 'p');
// MariaDB: SELECT `paid_on`, SUM(`amount`) OVER (ORDER BY `day` ASC RANGE BETWEEN 1 PRECEDING AND CURRENT ROW) AS `two_days` FROM (SELECT `paid_on`, `amount`, DENSE_RANK() OVER (ORDER BY `paid_on` ASC) AS `day` FROM `payments`) AS `p`
```

[↑ Back to top](#)

## GROUP BY extensions

Three SQL:1999 extensions for hierarchical / cube-style aggregation:

```php
// ROLLUP — nested totals
Expr::rollup('region', 'product');
// ROLLUP (`region`, `product`)

// CUBE — every combination of subtotals
Expr::cube('region', 'product');
// CUBE (`region`, `product`)

// GROUPING SETS — explicit list of grouping tuples
Expr::groupingSets(['region', 'product'], ['region'], []);
// GROUPING SETS ((`region`, `product`), (`region`), ())
```

All three return an `Expression\Grouping`, whose `GroupingMode` (`Rollup`, `Cube` or `Sets`) names the extension. The MariaDB dialect renders only a `ROLLUP` that is the whole `GROUP BY`, as `WITH ROLLUP`, and refuses the rest, and the SQLite dialect refuses all three ([Dialects](dialects.md#vendor-specific-feature-gates)). The `[]` in `groupingSets()` emits the grand-total grouping `()`. Use them inside `Select::groupBy()`:

```php
Select::create()
    ->select('region', Expr::sum('amount'))
    ->from('sales')
    ->groupBy(Expr::rollup('region', 'product'));
```

[↑ Back to top](#)

## UUID wrappers

UUIDs need transformation on engines that store them differently (PostgreSQL has native `UUID`, MariaDB simulates with `BINARY(16)`, SQLite keeps the text). Two wrappers handle the round trip transparently:

```php
// Value-side: marks a value as destined for a UUID column.
Expr::uuid('550e8400-e29b-41d4-a716-446655440000');
// PostgreSQL:      '550e8400-e29b-41d4-a716-446655440000'::uuid
// MariaDB:         UNHEX(REPLACE('550e8400-e29b-41d4-a716-446655440000', '-', ''))
// default, SQLite: '550e8400-e29b-41d4-a716-446655440000'
Expr::uuid(Expr::param('id'));   // sql: ? — a placeholder is wrapped too: ?::uuid on PostgreSQL

// Column-side: marks a column projection as UUID-typed. MariaDB decodes it with HEX() and restores
// the hyphens, putting the alias, or the column's own name, after the call so the projected
// column name stays intact.
Expr::uuidColumn('id');
// PostgreSQL:      "id"
// MariaDB:         LOWER(INSERT(INSERT(INSERT(INSERT(HEX(`id`), 9, 0, '-'), 14, 0, '-'), 19, 0, '-'), 24, 0, '-')) AS `id`
// default, SQLite: `id`
Expr::uuidColumn('id', 'user_id');
// MariaDB: LOWER(... HEX(`id`) ...) AS `user_id`
```

On MariaDB, `uuid()` refuses a [text that is not a UUID](dialects.md#text-that-is-not-a-uuid), which the server would store as NULL or as another UUID. PostgreSQL refuses it itself.

Where MariaDB's dialect keeps UUIDs in [MariaDB's own `UUID` type](dialects.md#mariadbs-own-uuid-type), `uuid()` writes `CAST('550e8400-…' AS UUID)` and `uuidColumn()` the column as it is.

`uuid()` returns an `Expression\UuidInput`, and `uuidColumn()` an `Expression\UuidOutput`. See [Dialects](dialects.md) for the exact per-vendor transformation, and [Renderers](renderers.md#the-engine-renderers) for the renderers that apply it.

[↑ Back to top](#)

## The incoming row of an upsert

`Expr::excluded()` names a column of the row an upsert tried to insert, for the update that resolves the conflict. Each engine spells it its own way, and the name is quoted whole, as one identifier:

```php
Expr::excluded('email');
// default, SQLite: EXCLUDED.`email`
// PostgreSQL:      EXCLUDED."email"
// MariaDB:         VALUES(`email`)
```

It returns an `Expression\Excluded`. Only the update of an upsert reads it: `doUpdate()`, `onConflictWhere()` and `onDuplicateKeyUpdate()`, which [INSERT](insert.md#portable-upsert--onconflict) shows.

[↑ Back to top](#)

## Prepared-statement parameters

```php
Expr::param(0);                  // parameters: [null] — key 0, no default
Expr::param(0, 1);               // parameters: [1] — key 0, default value 1
Expr::param('user_id');          // parameters: [null] — key 'user_id', no default
Expr::param('user_id', 1);       // parameters: [1] — key 'user_id', default value 1
```

Each is an `Expression\Param`, carrying its key and its default value. Used inside a builder, each becomes a `?` only when you call `prepare(Dialect)` — outside that context they throw — and the key is what `PreparedStatement::bind()` rebinds it by. See [Prepared statements](prepared-statements.md).

[↑ Back to top](#)

## Aliasing

Most expression types can carry an alias via `as()`, even after construction:

```php
Expr::col('email')->as('contact_email');
Expr::sum('amount')->as('total');
Expr::case('status')->when('active', 1)->else(0)->as('is_active');
```

**An alias renders only where it is SQL**: on an item of a select list or of a `RETURNING` list, and on an expression rendered on its own (`toSql()`, `prepare()`, `__toString()`). Anywhere else it is left out, because `AS` is a syntax error there: under `OVER`, in a comparison, as a function's argument, in `WHERE`, `HAVING`, `GROUP BY` or `ORDER BY`. That is what lets one aggregate appear in the select list and in `HAVING`:

```php
$count = Expr::count('*');

Select::create()->select('country', $count)->from('users')
    ->groupBy('country')
    ->having(Expr::binary($count, Binary::Gt, 10));
// SELECT `country`, COUNT(*) AS `COUNT` FROM `users` GROUP BY `country` HAVING (COUNT(*) > 10)
```

`Reference\Column` and `Reference\Identifier` deliberately don't accept aliases — they exist for contexts where aliases aren't valid SQL.

[↑ Back to top](#)
