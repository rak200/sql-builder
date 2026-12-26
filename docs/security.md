[← Docs index](README.md)

# Security

Under `prepare()` every value becomes a placeholder, and the engine receives the values apart from
the SQL, so no value can change what a statement does. Names are not values: a table, a column or an
alias is written into the SQL, quoted as an identifier. And a few inputs are SQL, which the statement
receives exactly as it was given.

```php
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Update;
```

## Contents

- [Inputs written as SQL](#inputs-written-as-sql)
- [Names](#names)
- [Values rendered inline](#values-rendered-inline)
- [Search terms](#search-terms)

[↑ Back to top](#)

## Inputs written as SQL

These inputs take SQL, and write it into the statement as it is. Nothing quotes it, escapes it or
checks it, so none of them may receive request data:

| Input | What it writes |
|-------|----------------|
| `Expr::raw($sql)` | `$sql`, wherever the expression goes |
| `Expr::sql($template, ...$values)` | `$template`, wherever the expression goes, with each placeholder replaced by its value. The values are values: they bind under `prepare()` |
| `Expr::func($name, ...$arguments)` | `$name`, upper-cased, in front of the parentheses. The arguments render as any expression does |
| `Window::frame($frame)` | `$frame`, inside the window's parentheses |
| `Window::rows($spec)`, `range($spec)`, `groups($spec)` | `ROWS`, `RANGE` or `GROUPS`, then `$spec` |
| `Check::condition($condition)`, given a string | `$condition`, inside `CHECK (...)`. An expression renders as any expression does |

A function's name is SQL like the rest:

```php
Expr::func('SLEEP(5) OR LOWER', 'name'); // SLEEP(5) OR LOWER(`name`)
```

Every other input is a name, a value, an enum case or an integer. Each input above takes a
`literal-string`, so PHPStan reports one built from anything but strings written in the code
([Static analysis](static-analysis.md#inputs-written-as-sql)).

[↑ Back to top](#)

## Names

A string the API reads as a name is quoted as an identifier, and the quote character inside it is
doubled, so a name cannot end its own quoting, whatever it holds:

```php
Select::create()->from('users')->orderBy('name` DESC; --');
// SELECT * FROM `users` ORDER BY `name`` DESC; --` ASC
```

A dot in it still separates a schema, a table and a column, unless
[`Name::escape()`](names.md#a-name-held-in-a-variable) escapes it.

Quoted is not the same as chosen. A name taken from a request still decides which table or column the
statement reads: an `orderBy()` given a request's sort key sorts by any column it names, a password
hash included, and the order of the rows tells the caller about the values in it. Map request data to
the names you allow, which `Expr::pick()` does: it takes the request's choice, each choice allowed
with the name it stands for, and what any other input stands for, and refuses one where nothing
does. The input only selects; it is never written into the statement.

```php
$request = ['sort' => 'joined'];

Select::create()->from('users')->orderBy(Expr::pick($request['sort'] ?? null, ['name' => 'name', 'joined' => 'created_at'], 'id'));
// SELECT * FROM `users` ORDER BY `created_at` ASC
Expr::pick('password_hash', ['name' => 'name', 'joined' => 'created_at']);
// InvalidArgumentException: The input is none of the choices allowed: name, joined.
```

The keys of `whereEquals()` and `Expr::equals()` are names as well. A request that chooses them can
filter on any column, a password hash included, and learn from the rows that come back what it
holds, so keep the keys you allow:

```php
$request = ['status' => 'open', 'password_hash' => '$2y$10$...'];
$filterable = ['status' => true, 'role' => true];

Select::create()->from('users')->whereEquals(array_intersect_key($request, $filterable));
// SELECT * FROM `users` WHERE (`status` = 'open')
```

The keys of `Insert::rows()` and `Update::setAll()` are names too. There, a request that chooses them writes any column it names, a role or a password hash included, which is mass assignment. Keep the keys you allow there as well:

```php
$request = ['name' => 'Eve', 'role' => 'admin'];
$writable = ['name' => true, 'email' => true];

Update::create()->table('users')->setAll(array_intersect_key($request, $writable))->where(Expr::eq('id', 7));
// UPDATE `users` SET `name` = 'Eve' WHERE (`id` = 7)
```

**A string is a name wherever an expression goes**: in `select()`, `groupBy()` and `orderBy()`, on
either side of `Expr::binary()`, as an argument of `Expr::func()`, of an aggregate or of a
[portable function](expressions.md#portable-functions) such as `Expr::concat()`, and in the
arithmetic helpers. So `Expr::binary('email', Binary::Eq, $input)` compares two columns when
`$input` names one, and `email` compared with itself matches every row where it is set; a rule the
package ships for PHPStan reports that call ([Static analysis](static-analysis.md#the-value-side-of-exprbinary)).
The value predicates read their second argument as a value, always:

```php
Expr::binary('email', Binary::Eq, 'email'); // (`email` = `email`)
Expr::eq('email', 'email');                 // sql: (`email` = ?)
```

**A string is a value where the API asks for one**: in `values()`, `set()`, `doUpdate()` and
`onDuplicateKeyUpdate()`, in a `MERGE` branch's values, in `Column::default()`, in the list of
`Expr::in()`, as the second argument of every value predicate, and as each value of a
`whereEquals()` or `Expr::equals()` map.

[↑ Back to top](#)

## Values rendered inline

`toSql()`, `__toString()` and a prepared statement's `toDebugSql()` write each value into the SQL,
quoted by the dialect. That rendering is for reading; run what `prepare()` returns, with its values
bound. The quoting holds only where the server reads strings the
way the dialect expects:

- **PostgreSQL with `standard_conforming_strings` off** reads a backslash inside a quoted string as
  an escape. The PostgreSQL dialect doubles only the quote, so a value with a backslash in it can end
  its own quoting: rendered inline, `\') OR (1=1) --` matched every row of a table on PostgreSQL 18.
  The setting is on by default there, and PostgreSQL 19 refuses to turn it off.
- **MariaDB on a connection in a multibyte character set other than UTF-8**, such as GBK, can read
  the first of the two backslashes the dialect writes for one as the second byte of a character, and
  the other backslash then escapes a quote. Rendered inline, `中\') OR (1=1) --` matched every row on
  MariaDB 12.3 and 13.1 with `charset=gbk`, and none with `charset=utf8mb4`.
- **MariaDB with `NO_BACKSLASH_ESCAPES`** cannot be led out of a value that way, as the dialect
  doubles the quote as well as the backslash, but it reads every backslash in the value twice.

**The separator of `Expr::stringAgg()` is written inline under `prepare()` too**, as MariaDB takes
no placeholder there, so the quoting above is all that holds it. Give it text of the application's
own, never a user's.

[↑ Back to top](#)

## Search terms

A value bound to `LIKE` cannot change what the statement does, but it is still a pattern: a `%` or
`_` in a search term is a wildcard, so a user who types `%` matches every row, and a term made of
wildcards makes the engine scan for them. `Expr::contains()`, `startsWith()` and `endsWith()` match
a term as it was typed, each of its characters matching itself:

```php
Expr::contains('name', '%');              // parameters: ['%!%%']
Expr::like('name', '%');                  // parameters: ['%'] — every name
```

[Searching text](expressions.md#searching-text) has them, and the match that ignores case.

[↑ Back to top](#)
