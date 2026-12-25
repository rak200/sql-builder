[← Docs index](README.md)

# Names — `Name`

A name is a string, with a dot between each two of its parts: `schema.table`, `table.column` or
`schema.table.column`. Each part is quoted on its own. **A dot that is part of a name is written
`\.`**, and `Name::escape()` escapes a name held in a variable.

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dml\Select;
```

## Contents

- [A dot that is part of a name](#a-dot-that-is-part-of-a-name)
- [A name held in a variable](#a-name-held-in-a-variable)
- [Names of one part](#names-of-one-part)

[↑ Back to top](#)

## A dot that is part of a name

PostgreSQL, MariaDB and SQLite all take a table called `user.rule`. Its dot is escaped wherever the
table is named:

```php
Select::create()->from('auth.user\.rule')->where(Expr::eq('auth.user\.rule.id', 1));
// SELECT * FROM `auth`.`user.rule` WHERE (`auth`.`user.rule`.`id` = 1)

Table::alter('auth.user')->renameTo('user\.rule')->toSql(new PostgresDialect());
// ALTER TABLE "auth"."user" RENAME TO "user.rule"
```

**Without the backslash, `auth.user.rule` has three parts.** PostgreSQL reads the first as a database,
and SQLite rejects the name. The MariaDB dialect, which writes a schema as a
[prefix](dialects.md#schema-simulation-mariadb) by default, names another table:

```php
Table::drop('auth.user\.rule')->toSql(new MariaDbDialect());
// DROP TABLE `auth_user.rule`

Table::drop('auth.user.rule')->toSql(new MariaDbDialect());
// DROP TABLE `auth_user_rule`
```

`\\` is a backslash, which only a name with one before a dot or another backslash needs. Before any
other character a backslash stands for itself, so `App\User` is written as it is. PHP reads `'\.'` and
`"\."` alike, as the backslash and the dot.

[↑ Back to top](#)

## A name held in a variable

**`Name::escape()` makes any text one part of a name.** It escapes the dots, and a backslash only
where it would read as an escape. It is for a name the code does not know, such as one read from the
database's catalog:

```php
$row = ['table_schema' => 'auth', 'table_name' => 'user.rule'];

Table::drop(Name::escape($row['table_schema']) . '.' . Name::escape($row['table_name']));
// DROP TABLE `auth`.`user.rule`
```

Unescaped, a dot in the text would name another table. The escape is not what keeps a name from
becoming SQL, as every name is quoted, and a name taken from a request is still the request's choice:
[Security](security.md#names) says how to keep it to the names you allow.

[↑ Back to top](#)

## Names of one part

An index's name, a user's in a [`Grant`](ddl.md#grant-and-revoke) or a `Revoke`, the constraint
`onConflictConstraint()` names and the column `Expr::excluded()` names have one part, so a dot in them needs no escape. An escaped one is the same name:

```php
Index::create('ix.kind')->table('events')->columns(['kind']);
// CREATE INDEX `ix.kind` ON `events` (`kind`)

Index::create('ix\.kind')->table('events')->columns(['kind']);
// CREATE INDEX `ix.kind` ON `events` (`kind`)
```

A column of `USING`, given to `joinUsing()` or `Expr::identifier()`, takes letters, digits and `_`
alone.

[↑ Back to top](#)
