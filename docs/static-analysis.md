[← Docs index](README.md)

# Static analysis

PHPStan can catch two mistakes in the code that builds a query, before the query runs: request data
reaching an input that is written into the SQL as it is, and request data on the value side of
`Expr::binary()`, which reads a string there as a column. The package's signatures carry the first,
and a rule it ships carries the second.

```php
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Expr;
```

## Contents

- [Inputs written as SQL](#inputs-written-as-sql)
- [The value side of `Expr::binary()`](#the-value-side-of-exprbinary)
- [Enabling the rule](#enabling-the-rule)

[↑ Back to top](#)

## Inputs written as SQL

Each input the [security page](security.md#inputs-written-as-sql) lists as written into the
statement as it is takes a `literal-string`: `Expr::raw()`, the template of `Expr::sql()`, the name
in `Expr::func()`, `Window::frame()`, `rows()`, `range()` and `groups()`, and `Check::condition()`
given a string. A `literal-string` is a string written in the code, or one built from such strings,
and PHPStan reports any other passed there: a `mixed`, as request data usually is, from level 5,
and any string from level 7, where it reports an argument it accepts only in part.

```php
Expr::raw($_GET['order'] ?? 'NOW()');                      // NOW() — reported: no literal-string
Expr::sql('NOW() - INTERVAL ? DAY', $_GET['days'] ?? 1);   // sql: NOW() - INTERVAL ? DAY
```

Nothing needs enabling for these. The types are in the signatures, so PHPStan reads them wherever it
analyses a call.

[↑ Back to top](#)

## The value side of `Expr::binary()`

`Expr::binary()` reads a plain string on either side as a column, so request data on its value side
names a column instead of carrying a value. The rule `Rak200\SqlBuilder\PHPStan\BinaryValueSideRule`
reports a string there that may not be text written in the code, a `mixed` included, at every level:

```php
Expr::binary('email', Binary::Eq, $_GET['email'] ?? 'email'); // (`email` = `email`) — reported
Expr::eq('email', $_GET['email'] ?? 'email');                  // sql: (`email` = ?)
```

The first compares `email` with itself, which matches every row where it is set. A value predicate
such as `Expr::eq()` reads its second argument as a value, always, and `Expr::ref()` names a column
on purpose; a string written in the code, a number and an expression all pass. The rule reads the
value side only: a column a request chooses is a name, which [`Expr::pick()`](security.md#names)
takes from a list of the ones allowed.

A report carries the identifier `sqlBuilder.binaryValueSide`, which is what a suppression names,
with its reason: `// @phpstan-ignore sqlBuilder.binaryValueSide (the reason)`. As any PHPStan rule
does, it implements `getNodeType()`, which names the static calls it reads, and `processNode()`,
which reports.

[↑ Back to top](#)

## Enabling the rule

With [phpstan/extension-installer](https://github.com/phpstan/extension-installer), the rule is on
once the package is installed: the package's `composer.json` names its `extension.neon`. Without the
installer, the project's own configuration includes that file:

```neon
includes:
    - vendor/rak200/sql-builder/extension.neon
```

[↑ Back to top](#)
