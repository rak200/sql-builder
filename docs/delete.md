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
- [Multi-table DELETE](#multi-table-delete)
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
refuses it before, or with no version. Before 11.6, a column is qualified with the table's own name,
but for a DELETE that reads other tables, whose form takes an alias in every version
([Multi-table DELETE](#multi-table-delete)):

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

## Multi-table DELETE

`using()` adds a table the DELETE reads, which the WHERE joins to the target: a row of the target
goes where some row of the other tables meets the WHERE. It may be called more than once, and each
dialect writes the tables its engine's way:

```php
$banned = Delete::create()
    ->from('users', 'u')
    ->using('audit', 'a')
    ->where(Expr::binary('u.id', Binary::Eq, Expr::ref('a.user_id')))
    ->andWhere(Expr::eq('a.action', 'banned'));
// default: DELETE FROM `users` AS `u` USING `audit` AS `a` WHERE ((`u`.`id` = `a`.`user_id`) AND (`a`.`action` = 'banned'))
// MariaDB: DELETE `u` FROM `users` AS `u`, `audit` AS `a` WHERE ((`u`.`id` = `a`.`user_id`) AND (`a`.`action` = 'banned'))
// SQLite: DELETE FROM `users` AS `u` WHERE EXISTS (SELECT 1 FROM `audit` AS `a` WHERE ((`u`.`id` = `a`.`user_id`) AND (`a`.`action` = 'banned')))
```

PostgreSQL writes `DELETE … USING`. MariaDB writes its multi-table DELETE, which names the table it
deletes from before `FROM`, by its alias or by its name, and takes the alias in every version. SQLite
has no `USING`, and its dialect moves the other tables into `WHERE EXISTS`, a subquery that holds the
statement's WHERE and deletes the same rows.

**MariaDB takes `ORDER BY` and `LIMIT` on a multi-table DELETE from 11.8**, and its dialect renders
them from that version and refuses them before, or with no version. No version takes `RETURNING`
there, and the dialect refuses it:

```php
(clone $banned)->orderBy('u.id')->limit(100)->toSql(new MariaDbDialect('11.8'));
// DELETE `u` FROM `users` AS `u`, `audit` AS `a` WHERE ((`u`.`id` = `a`.`user_id`) AND (`a`.`action` = 'banned')) ORDER BY `u`.`id` ASC LIMIT 100
(clone $banned)->limit(100)->toSql(new MariaDbDialect('11.4'));
// UnsupportedFeatureException: MariaDB supports ORDER BY and LIMIT on a multi-table DELETE from 11.8, and this dialect renders for 11.4.
(clone $banned)->returning('u.id')->toSql(new MariaDbDialect('13.1'));
// UnsupportedFeatureException: MariaDB does not support RETURNING on a multi-table DELETE.
```

`LIMIT` counts rows of the join there, as on a multi-table UPDATE: a user that two rows of `audit`
meet uses up two.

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

Supported on MariaDB, and beside `using()` from 11.8 ([Multi-table DELETE](#multi-table-delete)). PostgreSQL's DELETE has neither clause, and its dialects refuse both. SQLite has them only in a build compiled with `SQLITE_ENABLE_UPDATE_DELETE_LIMIT`, so its dialect refuses both as well.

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
refuses it. Beside `using()`, no MariaDB version takes it, and its dialect refuses it
([Multi-table DELETE](#multi-table-delete)).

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
