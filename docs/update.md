[← Docs index](README.md)

# UPDATE

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dml\Update;
```

## Contents

- [Basic UPDATE](#basic-update)
- [Table alias](#table-alias)
- [WHERE composition](#where-composition)
- [Multi-table UPDATE (PostgreSQL FROM)](#multi-table-update-postgresql-from)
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

## Multi-table UPDATE (PostgreSQL FROM)

```php
Update::create()
    ->table('users', 'u')
    ->set('name', Expr::ref('a.new_name'))
    ->from('audit', 'a')
    ->where(Expr::binary('u.id', Binary::Eq, Expr::ref('a.user_id')));
// UPDATE `users` AS `u` SET `name` = `a`.`new_name` FROM `audit` AS `a` WHERE ...
```

`from()` may be called multiple times for additional reference tables. On `MariaDbDialect` (base) the FROM clause is rejected with `UnsupportedFeatureException`. SQLite takes it from 3.33.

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

Supported on MariaDB. PostgreSQL's UPDATE has neither clause, and its dialects refuse both. SQLite has them only in a build compiled with `SQLITE_ENABLE_UPDATE_DELETE_LIMIT`, so its dialect refuses both as well.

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
version, or for none, refuses it.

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
