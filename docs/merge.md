[← Docs index](README.md)

# MERGE

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
```

SQL:2003 `MERGE` statement — combines INSERT / UPDATE / DELETE in one atomic write keyed on a join predicate. Accepted on the default dialect and on PostgreSQL from 15, through a dialect given that version or a later one; rejected by a PostgreSQL dialect for an earlier version or for none, on MariaDB and on SQLite.

## Contents

- [Anatomy](#anatomy)
- [Basic upsert pattern](#basic-upsert-pattern)
- [Using a subquery as the source](#using-a-subquery-as-the-source)
- [Branch helpers](#branch-helpers)
- [RETURNING](#returning)
- [Validation](#validation)
- [Dialect support](#dialect-support)

[↑ Back to top](#)

## Anatomy

```sql
MERGE INTO target [AS alias]
USING source [AS alias]
ON condition
WHEN MATCHED [AND pred] THEN UPDATE SET col = val, ...
WHEN MATCHED [AND pred] THEN DELETE
WHEN NOT MATCHED [AND pred] THEN INSERT (cols) VALUES (vals)
[RETURNING ...]
```

Branches are emitted in the order you add them. Each branch helper appends a `MergeClause` (`Rak200\SqlBuilder\Dml\MergeClause`): its kind, whether it is a MATCHED or a NOT MATCHED branch, its optional predicate, and the assignments or the insert columns and values it carries.

[↑ Back to top](#)

## Basic upsert pattern

```php
Merge::create()
    ->into('target', 't')
    ->using('source', 's')
    ->on(Expr::binary('t.id', Binary::Eq, Expr::ref('s.id')))
    ->whenMatchedUpdate(['name' => Expr::ref('s.name')])
    ->whenNotMatchedInsert(['id', 'name'], [Expr::ref('s.id'), Expr::ref('s.name')]);
// MERGE INTO `target` AS `t`
//   USING `source` AS `s`
//   ON (`t`.`id` = `s`.`id`)
//   WHEN MATCHED THEN UPDATE SET `name` = `s`.`name`
//   WHEN NOT MATCHED THEN INSERT (`id`, `name`) VALUES (`s`.`id`, `s`.`name`)
```

[↑ Back to top](#)

## Using a subquery as the source

```php
$source = Select::create()
    ->select('id', 'name', 'amount')
    ->from('staging')
    ->where(Expr::binary('imported_at', Binary::Is, null));

Merge::create()
    ->into('orders', 'o')
    ->using($source, 's')
    ->on(Expr::binary('o.id', Binary::Eq, Expr::ref('s.id')))
    ->whenMatchedUpdate(['amount' => Expr::ref('s.amount')])
    ->whenNotMatchedInsert(
        ['id', 'name', 'amount'],
        [Expr::ref('s.id'), Expr::ref('s.name'), Expr::ref('s.amount')]
    );
```

`using()` takes a set operation as well, under its alias ([A set as a relation](set-operations.md#a-set-as-a-relation)).

[↑ Back to top](#)

## Branch helpers

```php
$base = Merge::create()
    ->into('target', 't')
    ->using('source', 's')
    ->on(Expr::binary('t.id', Binary::Eq, Expr::ref('s.id')));

// Conditional update
(clone $base)->whenMatchedUpdate(
    ['name' => Expr::ref('s.name')],
    predicate: Expr::binary('s.priority', Binary::Gt, 5)
);
// ... WHEN MATCHED AND (`s`.`priority` > 5) THEN UPDATE SET `name` = `s`.`name`

// Delete branch (with optional predicate)
(clone $base)->whenMatchedDelete();
// ... WHEN MATCHED THEN DELETE
(clone $base)->whenMatchedDelete(predicate: Expr::binary('s.deleted', Binary::Eq, true));
// ... WHEN MATCHED AND (`s`.`deleted` = TRUE) THEN DELETE

// Insert branch (with optional predicate)
(clone $base)->whenNotMatchedInsert(['id', 'name'], [Expr::ref('s.id'), Expr::ref('s.name')]);
// ... WHEN NOT MATCHED THEN INSERT (`id`, `name`) VALUES (`s`.`id`, `s`.`name`)
(clone $base)->whenNotMatchedInsert(
    ['id'], [Expr::ref('s.id')],
    predicate: Expr::binary('s.active', Binary::Eq, true)
);
// ... WHEN NOT MATCHED AND (`s`.`active` = TRUE) THEN INSERT (`id`) VALUES (`s`.`id`)

// DO NOTHING — supported in both branches
(clone $base)->whenDoNothing(matched: true);
// ... WHEN MATCHED THEN DO NOTHING
(clone $base)->whenDoNothing(matched: false, predicate: Expr::binary('s.active', Binary::Eq, false));
// ... WHEN NOT MATCHED AND ... THEN DO NOTHING
```

[↑ Back to top](#)

## RETURNING

```php
Merge::create()
    ->into('users')
    ->using('staging')
    ->on(Expr::raw('TRUE'))
    ->whenMatchedDelete()
    ->returning('id');
// ... RETURNING `id`
```

PostgreSQL 17+ supports `RETURNING` on MERGE; on earlier engines the clause is emitted unconditionally and the database itself rejects it at parse time.

[↑ Back to top](#)

## Validation

Render-time checks fire from the renderer; calling `__toString()` / `toSql()` without one of these raises `InvalidArgumentException`:

- `into()` — target required
- `using()` — source required
- `on()` — join condition required. `on()` refuses, at once, a condition that holds for every
  row, as an [`Expr::and()` of no terms](expressions.md#logical-composition) does, which would pair
  every source row with every target row; an explicit `Expr::raw('TRUE')` says so on purpose
- at least one `whenMatchedXxx()` / `whenNotMatchedInsert()` / `whenDoNothing()`

`whenNotMatchedInsert()` also throws if the columns and values arrays have different lengths.

[↑ Back to top](#)

## Dialect support

| Dialect | Behaviour |
|---------|-----------|
| `DefaultDialect` | Renders the standard SQL:2003 form |
| `PostgresDialect`, from 15 | Renders the standard form; `RETURNING` from 17 |
| `PostgresDialect`, before 15 or with no version | `UnsupportedFeatureException` — use `Insert::onConflict()` |
| `MariaDbDialect` | `UnsupportedFeatureException` — neither MariaDB nor MySQL implements MERGE |
| `SqliteDialect` | `UnsupportedFeatureException` — SQLite does not implement MERGE |

For MariaDB / MySQL / PostgreSQL before 15 / SQLite, use [`Insert::onConflict()`](insert.md#portable-upsert--onconflict) for upsert behaviour.

[↑ Back to top](#)
