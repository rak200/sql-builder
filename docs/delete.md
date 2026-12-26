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
deletes from before `FROM`, by its alias or by its name. SQLite has no `USING`, and its dialect moves
the other tables into `WHERE EXISTS`, a subquery that holds the statement's WHERE and deletes the same
rows.

**MariaDB takes `ORDER BY` and `LIMIT` on a multi-table DELETE.** It takes no `RETURNING` there, and its
dialect refuses it:

```php
(clone $banned)->orderBy('u.id')->limit(100)->toSql(new MariaDbDialect());
// DELETE `u` FROM `users` AS `u`, `audit` AS `a` WHERE ((`u`.`id` = `a`.`user_id`) AND (`a`.`action` = 'banned')) ORDER BY `u`.`id` ASC LIMIT 100
(clone $banned)->returning('u.id')->toSql(new MariaDbDialect());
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

Supported on MariaDB, beside `using()` too ([Multi-table DELETE](#multi-table-delete)). PostgreSQL's DELETE has neither clause, and its dialect refuses both. SQLite has them only in a build compiled with `SQLITE_ENABLE_UPDATE_DELETE_LIMIT`, so its dialect refuses both as well.

[↑ Back to top](#)

## RETURNING

```php
Delete::create()
    ->from('users')
    ->where(Expr::binary('id', Binary::Eq, 1))
    ->returning('id', 'email');
// ... RETURNING `id`, `email`
```

Supported on PostgreSQL, SQLite and MariaDB. Beside `using()`, MariaDB does not take it, and its dialect
refuses it ([Multi-table DELETE](#multi-table-delete)).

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
