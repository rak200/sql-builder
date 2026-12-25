# sql-builder — Documentation

Fluent SQL query and schema builder for PHP 8.4+. Generates SQL strings via a type-safe, chainable API. **No ORM** — the library produces SQL only; you execute it yourself with PDO or any other layer.

For a package overview, see the [top-level README](../README.md).

## Table of contents

1. [Getting started](getting-started.md) — installation, first query, mental model
2. [Expressions](expressions.md) — the `Expr` factory: columns, values, operators, value predicates, row values, searching text, raw SQL with values, functions, aggregates, portable functions (`concat()`, `cast()`, `random()`, `extract()`, `dateAdd()`, `stringAgg()`) and `filter()`, CASE WHEN, UUID, parameters, grouping extensions
3. [Names](names.md) — the parts of a name, a dot that is part of one, written `\.`, and `Name::escape()` for a name held in a variable
4. [JSON documents](json.md) — `Expr::json()` read at a path with `path()`, as text with `text()`, tested for a key with `hasKey()`, searched for a scalar with `Expr::jsonContains()` and counted with `Expr::jsonLength()`; what each engine makes of a document, and its keys' escapes
5. [DML — SELECT](select.md) — `Select` builder: projections, DISTINCT ON, FROM, JOIN family (incl. NATURAL, USING, LATERAL), WHERE / AND / OR, `whereEquals()`, GROUP BY with ROLLUP/CUBE/GROUPING SETS, HAVING and `orHaving()`, ORDER BY, LIMIT/OFFSET, CTEs, window functions, conditional building with `when()` / `unless()` / `tap()`, resetting clauses, pagination with `page()`, `toCount()`, `toExists()` and keyset `seekAfter()`, row locks with `forUpdate()`, `forShare()`, `noWait()` and `skipLocked()`
6. [DML — INSERT](insert.md) — `Insert` builder: VALUES, rows from keyed records and `chunk()`, INSERT … SELECT, portable `onConflict()`, MariaDB `onDuplicateKeyUpdate()`, RETURNING
7. [DML — UPDATE](update.md) — `Update` builder: SET and `setAll()`, multi-table UPDATE with `from()` on every dialect, WHERE, ORDER BY / LIMIT (MariaDB), RETURNING
8. [DML — DELETE](delete.md) — `Delete` builder: multi-table DELETE with `using()` on every dialect, WHERE, ORDER BY / LIMIT (MariaDB), RETURNING
9. [DML — MERGE](merge.md) — SQL:2003 `Merge` builder with WHEN MATCHED / NOT MATCHED branches
10. [DML — Set operations](set-operations.md) — `Set` builder: UNION, EXCEPT and INTERSECT, each with or without ALL, and a set wherever a SELECT goes
11. [DDL](ddl.md) — `Table`, `Column`, `View`, `Sequence`, `Index`, `Schema`, `Grant`, `Revoke`, and constraints (`PrimaryKey`, `UniqueKey`, `ForeignKey`, `Check`); CREATE / ALTER / DROP / TRUNCATE, generated columns, comments, a table changed while it is in use, with `lock()`, `algorithm()` and `notValid()`, and indexes on expressions, partial, and built concurrently
12. [Migrations](migrations.md) — `reverse()`, the statement that undoes a DDL builder, its `Reversible` interface and its `IrreversibleException`, and undoing a list of statements; what each engine does beside a reverse, and a migration in a transaction
13. [Schema diff](schema-diff.md) — `Schema::diff()`, the `ALTER TABLE` between two definitions of a table: what it compares, columns renamed through `renamedColumns`, its reverse, a diff in a migration, and what each engine takes of one
14. [Dialects](dialects.md) — `Dialect` abstraction, `DefaultDialect`, MariaDB / PostgreSQL and their versions, `SqliteDialect`, `Dialect::fromPdo()`, `Dialect::fromDsn()`, vendor-specific feature gates and `Feature`, writing your own dialect
15. [Renderers](renderers.md) — the extension API: the `Dialect` contract, every renderer and the accessor that wires it in, the MariaDB, PostgreSQL and SQLite overrides, writing a renderer
16. [Statements](statements.md) — `Statement` and `PreparableStatement`, the types for code that receives a builder it did not build: which builder is which, `toStatements()`, running a list of them, and a statement of your own with `SingleStatement`
17. [Prepared statements](prepared-statements.md) — `prepare(Dialect)`, `Expr::param()`, one `?` per value on every dialect, rebinding a key with `bind()`, and reading a statement with its values written in, `toDebugSql()`
18. [PDO cookbook](pdo-cookbook.md) — running what the library renders: one dialect per connection, binding each value with its type, `RETURNING` or `lastInsertId()`, logging
19. [Security](security.md) — the inputs written as SQL, what is quoted as a name and what is bound as a value, choosing a name from a list with `Expr::pick()`, and why inline values are for reading
20. [Static analysis](static-analysis.md) — the inputs typed `literal-string`, the PHPStan rule for the value side of `Expr::binary()`, and enabling it

[↑ Back to top](#)

## Quick example

```php
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Dml\Select;

$query = Select::create()
    ->select('id', 'name', 'email')
    ->from('users', 'u')
    ->where(Expr::binary('u.active', Binary::Eq, 1))
    ->orderBy('u.name', Direction::ASC)
    ->limit(20);

echo $query;
// SELECT `id`, `name`, `email` FROM `users` AS `u` WHERE (`u`.`active` = 1) ORDER BY `u`.`name` ASC LIMIT 20
```

[↑ Back to top](#)

## Conventions used in these guides

- Code examples use the default dialect output (backticks) unless a vendor-specific section says otherwise.
- `Expr::binary($column, Binary::Eq, $value)` wraps its result in parentheses (`(a = b)`) — this is intentional to keep nested predicates unambiguous and is reflected in the example output.
- Where a feature is dialect-gated, the gate is noted inline (e.g. "PostgreSQL from 15", "MariaDB from 10.5").
- Every `php` block runs in CI, a page at a time, top to bottom, as one script. A page imports what its examples use, once, and defines every variable they read.
- A `//` comment on a statement's last line, or on the lines right below it, is what the statement must render. `...` stands for any text, a label such as `PostgreSQL:` renders through that dialect, `sql:` and `parameters:` read the prepared statement, and anything after ` — ` is a note. A comment after a blank line is prose.

[↑ Back to top](#)

## See also

- [`../README.md`](../README.md) — project overview, installation, status & roadmap
- [`../CHANGELOG.md`](../CHANGELOG.md) — version history with detailed change notes
- [`../CLAUDE.md`](../CLAUDE.md) — internal architecture notes (dialect layer, renderer composition, repo conventions)
