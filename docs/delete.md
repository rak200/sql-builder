[← Docs index](README.md)

# DELETE

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dml\Delete;
```

## Contents

- [Basic DELETE](#basic-delete)
- [Table alias](#table-alias)
- [WHERE composition](#where-composition)
- [Multi-table DELETE (PostgreSQL USING)](#multi-table-delete-postgresql-using)
- [ORDER BY and LIMIT (MySQL extension)](#order-by-and-limit-mysql-extension)
- [RETURNING](#returning)
- [Prepared statements](#prepared-statements)

[↑ Back to top](#)

## Basic DELETE

```php
Delete::create()
    ->from('users')
    ->where(Expr::binary('active', Binary::Eq, 0));
// DELETE FROM `users` WHERE (`active` = 0)
```

A `Delete` without `where()` deletes every row in the target table — the library does not refuse to render that. Be deliberate.

[↑ Back to top](#)

## Table alias

```php
Delete::create()
    ->from('users', 'u')
    ->where(Expr::binary('u.id', Binary::Eq, 1));
// DELETE FROM `users` AS `u` WHERE (`u`.`id` = 1)
```

MariaDB takes an alias on DELETE from 11.6, and a MariaDB dialect renders it from that version, and
refuses it before, or with no version. Before 11.6, a column is qualified with the table's own name:

```php
Delete::create()->from('users', 'u')->toSql(new MariaDbDialect('11.6')); // DELETE FROM `users` AS `u`
Delete::create()->from('users', 'u')->toSql(new MariaDbDialect('11.4')); // UnsupportedFeatureException: MariaDB supports an alias on DELETE from 11.6, and this dialect renders for 11.4.
```

[↑ Back to top](#)

## WHERE composition

```php
Delete::create()
    ->from('sessions')
    ->where(Expr::binary('expires_at', Binary::Lt, Expr::raw('NOW()')))
    ->andWhere(Expr::binary('user_id', Binary::Is, null));
```

`andWhere()` is an alias for `where()`; both AND-compose. `orWhere()` OR-composes.

`whereEquals()` matches each column of a map with its value, every value bound, as on
[SELECT](select.md#where). It refuses an empty map, with which the DELETE would remove every row:

```php
Delete::create()
    ->from('sessions')
    ->whereEquals(['id' => 42]);
// DELETE FROM `sessions` WHERE (`id` = 42)
Delete::create()
    ->from('sessions')
    ->whereEquals([]);
// InvalidArgumentException: whereEquals() takes at least one column on a DELETE, which would otherwise remove every row.
```

A condition that holds for every row is refused as well, in `where()`, `andWhere()` and `orWhere()`
alike: an [`Expr::and()` of no terms](expressions.md#logical-composition), or an `Expr::or()` that
one of those settles. A filter list on a write that comes back empty is a mistake to stop, as the
empty map is:

```php
Delete::create()
    ->from('sessions')
    ->where(Expr::and());
// InvalidArgumentException: The condition holds for every row, as an Expr::and() of no terms does, and on a DELETE would remove every row.
```

[↑ Back to top](#)

## Multi-table DELETE (PostgreSQL USING)

```php
Delete::create()
    ->from('users', 'u')
    ->using('audit', 'a')
    ->where(Expr::binary('u.id', Binary::Eq, Expr::ref('a.user_id')))
    ->andWhere(Expr::eq('a.action', 'banned'));
// DELETE FROM `users` AS `u` USING `audit` AS `a` WHERE ...
```

`using()` may be called multiple times for additional reference tables. On `MariaDbDialect` (base) the USING clause is rejected with `UnsupportedFeatureException`, and the SQLite dialect rejects it too: a subquery in `WHERE` is SQLite's form.

[↑ Back to top](#)

## ORDER BY and LIMIT (MySQL extension)

```php
Delete::create()
    ->from('users')
    ->where(Expr::binary('active', Binary::Eq, 0))
    ->orderBy('created_at', Direction::ASC)
    ->limit(100);
// DELETE FROM `users` WHERE ... ORDER BY `created_at` ASC LIMIT 100
```

Supported on MariaDB. PostgreSQL's DELETE has neither clause, and its dialects refuse both. SQLite has them only in a build compiled with `SQLITE_ENABLE_UPDATE_DELETE_LIMIT`, so its dialect refuses both as well.

[↑ Back to top](#)

## RETURNING

```php
Delete::create()
    ->from('users')
    ->where(Expr::binary('id', Binary::Eq, 1))
    ->returning('id', 'email');
// ... RETURNING `id`, `email`
```

Supported on PostgreSQL, on SQLite from 3.35, and on MariaDB from 10.0.5, through a dialect given
that version or a later one, as `Dialect::fromPdo()` gives; a MariaDB dialect with no version
refuses it.

[↑ Back to top](#)

## Prepared statements

```php
Delete::create()
    ->from('users')
    ->where(Expr::binary('id', Binary::Eq, Expr::param(0)))
    ->prepare(new DefaultDialect());
// sql:        DELETE FROM `users` WHERE (`id` = ?)
// parameters: [null]
```

[↑ Back to top](#)
