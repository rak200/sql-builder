[← Docs index](README.md)

# UPDATE

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dml\Update;
```

## Contents

- [Basic UPDATE](#basic-update)
- [Table alias](#table-alias)
- [WHERE composition](#where-composition)
- [Multi-table UPDATE](#multi-table-update)
- [ORDER BY and LIMIT (MySQL extension)](#order-by-and-limit-mysql-extension)
- [RETURNING](#returning)
- [Prepared statements](#prepared-statements)

[↑ Back to top](#)

## Basic UPDATE

```php
Update::create()
    ->table('users')
    ->set('name', 'New Name')
    ->set('updated_at', Expr::raw('NOW()'))
    ->where(Expr::binary('id', Binary::Eq, 1));
// UPDATE `users` SET `name` = 'New Name', `updated_at` = NOW() WHERE (`id` = 1)
```

`set()` adds (or replaces) an assignment. Scalars are wrapped in `Expr::val()`; pre-built expressions pass through.

`setAll()` adds one for each entry of a map, which is how keyed data arrives:

```php
Update::create()
    ->table('users')
    ->setAll(['name' => 'New Name', 'email' => 'new@example.com'])
    ->where(Expr::eq('id', 42));
// UPDATE `users` SET `name` = 'New Name', `email` = 'new@example.com' WHERE (`id` = 42)
```

An empty map adds none, and the statement still refuses to render without an assignment. The keys are names, which a request may not choose: a map built from one assigns whatever columns it names, a role included ([Security](security.md#names)).

[↑ Back to top](#)

## Table alias

```php
Update::create()
    ->table('users', 'u')
    ->set('email', 'new@example.com')
    ->where(Expr::binary('u.id', Binary::Eq, 1));
// UPDATE `users` AS `u` SET `email` = 'new@example.com' WHERE (`u`.`id` = 1)
```

[↑ Back to top](#)

## WHERE composition

```php
Update::create()
    ->table('users')
    ->set('active', 0)
    ->where(Expr::lt('last_login', '2020-01-01'))
    ->andWhere(Expr::binary('active', Binary::Eq, 1))
    ->orWhere(Expr::binary('email', Binary::Is, null));
```

`andWhere()` is an alias for `where()`; both AND-compose. `orWhere()` OR-composes.

`whereEquals()` matches each column of a map with its value, every value bound, as on
[SELECT](select.md#where). It refuses an empty map, with which the UPDATE would change every row:

```php
Update::create()
    ->table('users')
    ->set('active', 0)
    ->whereEquals(['id' => 42]);
// UPDATE `users` SET `active` = 0 WHERE (`id` = 42)
Update::create()
    ->table('users')
    ->set('active', 0)
    ->whereEquals([]);
// InvalidArgumentException: whereEquals() takes at least one column on an UPDATE, which would otherwise change every row.
```

A condition that holds for every row is refused as well, in `where()`, `andWhere()` and `orWhere()`
alike: an [`Expr::and()` of no terms](expressions.md#logical-composition), or an `Expr::or()` that
one of those settles. A filter list on a write that comes back empty is a mistake to stop, as the
empty map is:

```php
Update::create()
    ->table('users')
    ->set('active', 0)
    ->where(Expr::and());
// InvalidArgumentException: The condition holds for every row, as an Expr::and() of no terms does, and on an UPDATE would change every row.
```

[↑ Back to top](#)

## Multi-table UPDATE

`from()` adds a table the UPDATE reads, which the WHERE joins to the target. It may be called more
than once, and each dialect writes the tables its engine's way:

```php
$renamed = Update::create()
    ->table('users', 'u')
    ->set('name', Expr::ref('a.new_name'))
    ->from('audit', 'a')
    ->where(Expr::binary('u.id', Binary::Eq, Expr::ref('a.user_id')));
// default, SQLite: UPDATE `users` AS `u` SET `name` = `a`.`new_name` FROM `audit` AS `a` WHERE (`u`.`id` = `a`.`user_id`)
// MariaDB: UPDATE `users` AS `u`, `audit` AS `a` SET `u`.`name` = `a`.`new_name` WHERE (`u`.`id` = `a`.`user_id`)
```

PostgreSQL and SQLite write `UPDATE … FROM`, which SQLite took in 3.33, before the oldest version its
dialect renders for. MariaDB lists the tables beside the target, as its multi-table UPDATE does, and
qualifies each column the statement sets with the target's alias, or with its name where it has
none: unqualified, a column that two of the tables share is ambiguous to MariaDB, and PostgreSQL and
SQLite refuse a qualified one. A column given qualified is written as it is on every dialect, so only
MariaDB runs it, and there it may name another of the tables, which the UPDATE then sets too.

**Where more than one row of the other tables meets the WHERE for one row of the target, which of
them sets it is not defined.** With two rows of `audit` for one user, MariaDB and PostgreSQL took the
first and SQLite the second. Make the WHERE meet one row, or take the value from a subquery that
picks it.

**MariaDB refuses `ORDER BY` and `RETURNING` beside `from()`.** It has no multi-table UPDATE with
`RETURNING` in any version. It runs a sorted one, but where the sort goes through a temporary table it
sets each row from the last row the join read instead of the row it updates, with no error and no
warning ([MDEV-41585](https://jira.mariadb.org/browse/MDEV-41585), open): sorting on a column of
`audit` was enough on every release measured, 10.4 to 13.1. `LIMIT` stays, and counts rows of the
join, so a user that two rows of `audit` meet uses up two:

```php
(clone $renamed)->limit(100)->toSql(new MariaDbDialect());
// UPDATE `users` AS `u`, `audit` AS `a` SET `u`.`name` = `a`.`new_name` WHERE (`u`.`id` = `a`.`user_id`) LIMIT 100
(clone $renamed)->orderBy('a.id')->toSql(new MariaDbDialect());
// UnsupportedFeatureException: MariaDB can take the values of a sorted multi-table UPDATE from the wrong rows of the join (MDEV-41585), so ORDER BY is refused beside from(); sort an UPDATE of one table that reads the others in a subquery.
```

[↑ Back to top](#)

## ORDER BY and LIMIT (MySQL extension)

```php
Update::create()
    ->table('users')
    ->set('processed', 1)
    ->where(Expr::binary('processed', Binary::Eq, 0))
    ->orderBy('priority', Direction::DESC)
    ->limit(100);
// UPDATE `users` SET `processed` = 1 WHERE ... ORDER BY `priority` DESC LIMIT 100
```

Supported on MariaDB, but for `ORDER BY` beside `from()` ([Multi-table UPDATE](#multi-table-update)). PostgreSQL's UPDATE has neither clause, and its dialects refuse both. SQLite has them only in a build compiled with `SQLITE_ENABLE_UPDATE_DELETE_LIMIT`, so its dialect refuses both as well.

[↑ Back to top](#)

## RETURNING

```php
Update::create()
    ->table('users')
    ->set('email', 'new@example.com')
    ->where(Expr::binary('id', Binary::Eq, 1))
    ->returning('id', 'email');
// ... RETURNING `id`, `email`
```

Supported on PostgreSQL, on SQLite from 3.35, and on MariaDB from 13.0, through a dialect given
that version or a later one, as `Dialect::fromPdo()` gives; a MariaDB dialect for an earlier
version, or for none, refuses it. Beside `from()`, no MariaDB version takes it, and its dialect
refuses it ([Multi-table UPDATE](#multi-table-update)).

[↑ Back to top](#)

## Prepared statements

```php
Update::create()
    ->table('users')
    ->set('email', Expr::param('email'))
    ->where(Expr::binary('id', Binary::Eq, Expr::param('id')))
    ->prepare(new DefaultDialect());
// sql:        UPDATE `users` SET `email` = ? WHERE (`id` = ?)
// parameters: [null, null] — until bind('email', …) and bind('id', …) set them
```

See [Prepared statements](prepared-statements.md) for the binder semantics.

[↑ Back to top](#)
