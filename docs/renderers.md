[← Docs index](README.md)

# Renderers

```php
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
```

The extension API a dialect is written against. [Dialects](dialects.md) covers choosing one; this
page covers changing how one renders, down to a single component.

## Contents

- [How a dialect renders](#how-a-dialect-renders)
- [The `Dialect` contract](#the-dialect-contract)
- [The engine renderers](#the-engine-renderers)
- [Writing a renderer](#writing-a-renderer)

## How a dialect renders

Every renderable component — a statement, a clause, an expression, a DDL object — has one
`render*()` method on `Dialect` and one renderer class that does the work.

- **`DefaultDialect` composes the renderers.** Each `render*()` delegates to a protected accessor
  that builds its renderer once and keeps it: `renderSelect()` calls `selectRenderer()`, which
  returns a `SelectRenderer` bound to the dialect. A dialect changes one rendering by overriding one
  accessor.
- **A renderer holds the dialect it was built for**, and renders nested components through it:
  `$this->dialect->renderExpression()` for any expression, `quoteIdentifier()`,
  `quoteSingleIdentifier()` and `quoteValue()` for names and literals. However deep a statement nests, it renders with one dialect.
- **`renderExpression()` dispatches by type.** It takes any `ExpressionInterface` and calls the
  `render*()` method for its concrete class, which is what lets a renderer render an operand without
  knowing what it is.
- **`renderProjection()` renders an expression where its alias is SQL**, and a renderer appends an
  alias only when `$this->dialect->isProjection($component)` says so. The statement renderers call
  it for each item of a select list and of a `RETURNING` list, and an expression's own `toSql()`,
  `prepare()` and `__toString()` call it too. Everything nested inside renders through
  `renderExpression()` and carries no alias, so an aggregate's default alias stays out of `OVER`,
  `HAVING` and every operand. A renderer for another engine follows the same check.
- **`ComponentRenderer` is the interface every renderer implements, and it declares no method.**
  Each renderer's `render()` takes its own component type, which one PHP signature cannot express.
- **`DefaultDialect::__clone()` drops the cached renderers.** `withBinder()` returns a clone with a
  binder attached, and the clone then builds renderers bound to itself instead of sharing the
  original's.
- **`newBinder()` returns the binder `prepare()` fills**: a `Binder`, on every dialect here.
  [Prepared statements](prepared-statements.md) describes the placeholders it emits, and why a
  binder for another engine emits `?` and records where each key landed.
- **A renderer keeps each piece that holds a placeholder, once, in the order its value was bound.**
  Under `prepare()`, the binder finds each placeholder again in the finished SQL to record where it
  sits, and refuses SQL in which one was moved, copied or dropped, with `LogicException`, since its
  values would bind to the wrong placeholders. A literal question mark is written as
  `$this->dialect->binder?->questionMark() ?? '?'`, which is the `??` PDO reads as one under
  `prepare()`, and stays `?` inline.

[↑ Back to top](#)

## The `Dialect` contract

One method per component. The renderer classes live under `Rak200\SqlBuilder\Dialect\Renderer\`, and
the components under `Rak200\SqlBuilder\`.

| Method | Renders | Default renderer | Accessor |
|--------|---------|------------------|----------|
| `renderSelect()` | `Dml\Select` | `Dml\SelectRenderer` | `selectRenderer()` |
| `renderInsert()` | `Dml\Insert` | `Dml\InsertRenderer` | `insertRenderer()` |
| `renderUpdate()` | `Dml\Update` | `Dml\UpdateRenderer` | `updateRenderer()` |
| `renderDelete()` | `Dml\Delete` | `Dml\DeleteRenderer` | `deleteRenderer()` |
| `renderSet()` | `Dml\Set` | `Dml\SetRenderer` | `setRenderer()` |
| `renderCte()` | `Dml\Cte` | `Dml\CteRenderer` | `cteRenderer()` |
| `renderMerge()` | `Dml\Merge` | `Dml\MergeRenderer` | `mergeRenderer()` |
| `renderTable()` | `Ddl\Table` | `Ddl\TableRenderer` | `tableRenderer()` |
| `renderTableStatements()` | `Ddl\Table` | `Ddl\TableRenderer::renderStatements()` | `tableRenderer()` |
| `renderColumn()` | `Ddl\Column` | `Ddl\ColumnRenderer` | `columnRenderer()` |
| `renderView()` | `Ddl\View` | `Ddl\ViewRenderer` | `viewRenderer()` |
| `renderSequence()` | `Ddl\Sequence` | `Ddl\SequenceRenderer` | `sequenceRenderer()` |
| `renderEnumType()` | `Ddl\EnumType` | `Ddl\EnumTypeRenderer` | `enumTypeRenderer()` |
| `renderIndex()` | `Ddl\Index` | `Ddl\IndexRenderer` | `indexRenderer()` |
| `renderIndexDefinition()` | `Ddl\Index`, inside its `Ddl\Table` | `Ddl\IndexRenderer::renderDefinition()` | `indexRenderer()` |
| `renderSchema()` | `Ddl\Schema` | `Ddl\SchemaRenderer` | `schemaRenderer()` |
| `renderGrant()` | `Ddl\Grant` | `Ddl\PrivilegeRenderer::renderGrant()` | `privilegeRenderer()` |
| `renderRevoke()` | `Ddl\Revoke` | `Ddl\PrivilegeRenderer::renderRevoke()` | `privilegeRenderer()` |
| `renderRevokeStatements()` | `Ddl\Revoke` | `Ddl\PrivilegeRenderer::renderRevokeStatements()` | `privilegeRenderer()` |
| `renderPrimaryKey()` | `Ddl\PrimaryKey` | `Ddl\PrimaryKeyRenderer` | `primaryKeyRenderer()` |
| `renderUniqueKey()` | `Ddl\UniqueKey` | `Ddl\UniqueKeyRenderer` | `uniqueKeyRenderer()` |
| `renderForeignKey()` | `Ddl\ForeignKey` | `Ddl\ForeignKeyRenderer` | `foreignKeyRenderer()` |
| `renderCheck()` | `Ddl\Check` | `Ddl\CheckRenderer` | `checkRenderer()` |
| `renderBinaryExpression()` | `Common\Expression\Binary` | `Common\BinaryExpressionRenderer` | `binaryExpressionRenderer()` |
| `renderUnaryExpression()` | `Common\Expression\Unary` | `Common\UnaryExpressionRenderer` | `unaryExpressionRenderer()` |
| `renderCaseExpression()` | `Common\Expression\CaseWhen` | `Common\CaseExpressionRenderer` | `caseExpressionRenderer()` |
| `renderColumnExpression()` | `Common\Expression\Column` | `Common\ColumnExpressionRenderer` | `columnExpressionRenderer()` |
| `renderColumnReference()` | `Common\Reference\Column` | `Common\ColumnReferenceRenderer` | `columnReferenceRenderer()` |
| `renderValueExpression()` | `Common\Expression\Value` | `Common\ValueExpressionRenderer` | `valueExpressionRenderer()` |
| `renderParameterExpression()` | `Common\Expression\Param` | `Common\ParameterExpressionRenderer` | `parameterExpressionRenderer()` |
| `renderUuidInputExpression()` | `Common\Expression\UuidInput` | `Common\UuidInputExpressionRenderer` | `uuidInputExpressionRenderer()` |
| `renderUuidOutputExpression()` | `Common\Expression\UuidOutput` | `Common\UuidOutputExpressionRenderer` | `uuidOutputExpressionRenderer()` |
| `renderRawExpression()` | `Common\Expression\Raw` | `Common\RawExpressionRenderer` | `rawExpressionRenderer()` |
| `renderSqlExpression()` | `Common\Expression\Sql` | `Common\SqlExpressionRenderer` | `sqlExpressionRenderer()` |
| `renderTruthExpression()` | `Common\Expression\Truth` | `Common\TruthExpressionRenderer` | `truthExpressionRenderer()` |
| `renderRowExpression()` | `Common\Expression\Row` | `Common\RowExpressionRenderer` | `rowExpressionRenderer()` |
| `renderFunctionExpression()` | `Common\Expression\Func` | `Common\FunctionExpressionRenderer` | `functionExpressionRenderer()` |
| `renderConcatExpression()` | `Common\Expression\Concat` | `Common\ConcatExpressionRenderer` | `concatExpressionRenderer()` |
| `renderCastExpression()` | `Common\Expression\Cast` | `Common\CastExpressionRenderer` | `castExpressionRenderer()` |
| `renderRandomExpression()` | `Common\Expression\Random` | `Common\RandomExpressionRenderer` | `randomExpressionRenderer()` |
| `renderExtractExpression()` | `Common\Expression\Extract` | `Common\ExtractExpressionRenderer` | `extractExpressionRenderer()` |
| `renderDateAddExpression()` | `Common\Expression\DateAdd` | `Common\DateAddExpressionRenderer` | `dateAddExpressionRenderer()` |
| `renderStringAggExpression()` | `Common\Expression\StringAgg` | `Common\StringAggExpressionRenderer` | `stringAggExpressionRenderer()` |
| `renderJsonExpression()` | `Common\Expression\Json` | `Common\JsonExpressionRenderer` | `jsonExpressionRenderer()` |
| `renderJsonTextExpression()` | `Common\Expression\JsonText` | `Common\JsonTextExpressionRenderer` | `jsonTextExpressionRenderer()` |
| `renderJsonHasKeyExpression()` | `Common\Expression\JsonHasKey` | `Common\JsonHasKeyExpressionRenderer` | `jsonHasKeyExpressionRenderer()` |
| `renderJsonContainsExpression()` | `Common\Expression\JsonContains` | `Common\JsonContainsExpressionRenderer` | `jsonContainsExpressionRenderer()` |
| `renderJsonLengthExpression()` | `Common\Expression\JsonLength` | `Common\JsonLengthExpressionRenderer` | `jsonLengthExpressionRenderer()` |
| `renderGroupingExpression()` | `Common\Expression\Grouping` | `Common\GroupingExpressionRenderer` | `groupingExpressionRenderer()` |
| `renderExistsExpression()` | `Common\Expression\Exists` | `Common\ExistsExpressionRenderer` | `existsExpressionRenderer()` |
| `renderNextValueExpression()` | `Common\Expression\NextValue` | `Common\NextValueExpressionRenderer` | `nextValueExpressionRenderer()` |
| `renderExcludedExpression()` | `Common\Expression\Excluded` | `Common\ExcludedExpressionRenderer` | `excludedExpressionRenderer()` |
| `renderLikeExpression()` | `Common\Expression\Like` | `Common\LikeExpressionRenderer` | `likeExpressionRenderer()` |
| `renderRegexpExpression()` | `Common\Expression\Regexp` | `Common\RegexpExpressionRenderer` | `regexpExpressionRenderer()` |
| `renderSubqueryExpression()` | `Common\Expression\Subquery` | `Common\SubqueryExpressionRenderer` | `subqueryExpressionRenderer()` |
| `renderSimpleIdentifier()` | `Common\Reference\Identifier` | `Common\SimpleIdentifierRenderer` | `simpleIdentifierRenderer()` |
| `renderTableReference()` | `Common\Reference\Table` | `Common\TableReferenceRenderer` | `tableReferenceRenderer()` |
| `renderOrder()` | `Common\Order` | `Common\OrderRenderer` | `orderRenderer()` |
| `renderJoin()` | `Common\Join` | `Common\JoinRenderer` | `joinRenderer()` |
| `renderWindow()` | `Common\Window` | `Common\WindowRenderer` | `windowRenderer()` |
| `renderWindowExpression()` | `Common\Expression\Window` | `Common\WindowExpressionRenderer` | `windowExpressionRenderer()` |

Three methods sit beside them and reach every renderer at once, because the renderers quote through
them: `quoteIdentifier()`, which quotes each part of a qualified name on its own;
`quoteSingleIdentifier()`, which quotes one identifier whole, as an index's name is; and
`quoteValue()`. The schema-simulation hooks, `resolveTableName()` and
`resolveColumnReference()`, are overrides of the same kind, described in
[Dialects](dialects.md#schema-simulation-mariadb). So are two more: `unboundedLimit()`, the LIMIT an
OFFSET given alone renders after, which is `-1` by default and on SQLite, the largest unsigned
BIGINT on MariaDB, and none on PostgreSQL; and `columnType()`, the type name and size a column
renders with, which MariaDB, PostgreSQL and SQLite override. Its attributes, `UNSIGNED`, `CHARACTER SET`
and `COLLATE`, are part of it, through the protected `columnAttributes()`, which refuses each on a type
that has none, and which PostgreSQL and SQLite override to refuse the first two. Each `columnType()` checks the size through the
protected `columnSize()`, even where its name for the type takes none, as SQLite's `TEXT` and
MariaDB's `BINARY(16)` do: it refuses a scale on any type but `Decimal`, and a `Decimal`'s precision
of 0. For an `Enum` and a `Set` it gives the values instead, through the protected `columnValues()`,
which MariaDB overrides to refuse one that ends with a space; PostgreSQL's and SQLite's `columnType()`
refuse both types. For an `Enum` that names an [enumerated type](ddl.md#enumerated-type), the default
`columnType()` and PostgreSQL's write that name in place of the size, and MariaDB's goes on writing
the values.

A dialect or a renderer that takes a name apart does it with `Name`, which leaves an
[escaped dot](names.md) in its part. `Name::parts()` gives the parts as they are written, and
`Name::isQualified()` whether there is more than one. `Name::unqualified()` is the last,
`Name::qualifier()` what comes before it, and `Name::unescape()` the text a part stands for.

Three more reach no renderer. `parameterValue()` is the value a placeholder carries for a value a
statement was given: a backed enum's value, a date and time's text, a `Stringable`'s string, or a
refusal for what PDO cannot bind. `PreparedStatement` calls it for every value, under `prepare()` and
in `bind()`. `checkUuid()` refuses a value in `Expr::uuid()` that the engine would keep as something
else, which on MariaDB is any that is not a UUID, and refuses nothing by default. The renderer asks it
about a literal. For a key it calls the binder's `expectUuid()`, and `PreparedStatement` asks about each
value the key is given. `dateTimeLiteral()` is the text a date and time is written as, inline and bound, which
PostgreSQL overrides to add the UTC offset.

[↑ Back to top](#)

## The engine renderers

Each extends the default renderer of the same name and changes only what its engine needs.

### MariaDB

`MariaDbDialect` wires these in, from `Rak200\SqlBuilder\Dialect\MariaDb\Renderer\`:

| Renderer | What it changes |
|----------|-----------------|
| `BinaryExpressionRenderer` | spells `IS NOT DISTINCT FROM` as `a <=> b`, and `IS DISTINCT FROM` as `NOT (a <=> b)` |
| `CastExpressionRenderer` | names the types as MariaDB's `CAST` takes them: `SIGNED`, `DOUBLE`, `CHAR` and `DATETIME` |
| `ColumnRenderer` | writes no `NULL` beside a generated column, and refuses `NOT NULL` and a primary key on one; refuses a comment past 1024 characters or with a character beyond U+FFFF |
| `ConcatExpressionRenderer` | writes `CONCAT()`, as MariaDB reads the standard operator as a logical OR |
| `DateAddExpressionRenderer` | writes `DATE_ADD(x, INTERVAL n unit)`, which keeps a `DATE` a `DATE` |
| `DeleteRenderer` | writes `USING` as a multi-table DELETE, `DELETE x FROM t AS x, s`, and refuses `RETURNING` there |
| `EnumTypeRenderer` | refuses every statement of an enumerated type, since each `ENUM` column holds its own values |
| `ForeignKeyRenderer` | refuses `SET DEFAULT`, which MariaDB takes without an error and runs as `RESTRICT` |
| `FunctionExpressionRenderer` | moves an aggregate's filter into its argument, as a `CASE` that gives NULL for a row it leaves out, and refuses it on any function but `COUNT`, `SUM`, `AVG`, `MIN` and `MAX` |
| `GroupingExpressionRenderer` | refuses `CUBE`, `GROUPING SETS`, and a `ROLLUP` that `WITH ROLLUP` cannot express |
| `IndexRenderer` | renders `DROP INDEX name ON table`, and refuses `CASCADE`; writes the method after the keys and `concurrently()` as `LOCK=NONE`, a concurrent drop as `ALTER TABLE … DROP INDEX`; refuses an expression or a NULLs placement as a key, `WHERE`, `INCLUDE`, and a method other than `BTree` |
| `ExcludedExpressionRenderer` | writes the incoming row's column as `VALUES(column)`, as MariaDB has no `EXCLUDED` row |
| `InsertRenderer` | renders `onConflict()->doUpdate()` as `ON DUPLICATE KEY UPDATE`, and `doNothing()` as one that sets a column to itself; writes `defaultValues()` as `() VALUES ()`; refuses a constraint as the conflict target and a conflict `WHERE` |
| `JoinRenderer` | refuses a `LATERAL` join and a `FULL` join |
| `JsonContainsExpressionRenderer` | writes `JSON_CONTAINS(x, ?)`, which also searches an array inside the array |
| `JsonExpressionRenderer` | reads a path with `JSON_EXTRACT(doc, '$."key"[0]')` |
| `JsonLengthExpressionRenderer` | tests for an array with `JSON_TYPE()` before `JSON_LENGTH()`, which also counts an object's members and gives 1 for a scalar |
| `JsonTextExpressionRenderer` | writes `CASE JSON_TYPE(x) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(x) END`, as `JSON_UNQUOTE()` gives a JSON `null` as the text `null` |
| `MergeRenderer` | refuses MERGE, which neither MariaDB nor MySQL implements |
| `NativeUuidInputExpressionRenderer` | with [`UuidStorage::Native`](dialects.md#mariadbs-own-uuid-type), in place of `UuidInputExpressionRenderer`: casts a literal or a placeholder with `CAST(… AS UUID)`; the column is read by the default renderer |
| `OrderRenderer` | emulates `NULLS FIRST` / `NULLS LAST` with `expr IS NULL DESC` / `ASC` |
| `RandomExpressionRenderer` | writes `RAND()` |
| `RegexpExpressionRenderer` | puts the pattern behind `(?-i)`, or `(?i)` to ignore case, so that `REGEXP` does not follow the collation |
| `SchemaRenderer` | refuses CREATE, ALTER and DROP SCHEMA, since a schema there is a database |
| `PrivilegeRenderer` | writes every table of a schema as `database.*`, the name escaped as the pattern it is read as, and refuses it where a schema is a prefix; writes the grant option as one more privilege in a REVOKE, and gives it a statement of its own beside `ALL PRIVILEGES` in `renderRevokeStatements()`; refuses privileges on a schema itself, on its future tables and on sequences, `TRUNCATE`, `ALL PRIVILEGES` on columns, the grant option of some privileges alone, and `CASCADE` |
| `SelectRenderer` | renders a `GROUP BY` that is one `ROLLUP` as `WITH ROLLUP`, and refuses it beside `ORDER BY`; writes a share lock as `LOCK IN SHARE MODE`, and refuses a lock that names its tables; refuses `DISTINCT ON` |
| `SequenceRenderer` | writes `NOCACHE` and `NOCYCLE`, and refuses DROP SEQUENCE's `CASCADE` and `RESTRICT` |
| `SetRenderer` | reads an operand with a `WITH` of its own from a named derived table, as MariaDB parses no `WITH` inside an operand in parentheses |
| `StringAggExpressionRenderer` | writes `GROUP_CONCAT(x ORDER BY … SEPARATOR ', ')`, with a filter as a `CASE` in its argument |
| `TableRenderer` | renders a `PrimaryKey` given to `dropConstraint()` as `DROP PRIMARY KEY`, MariaDB naming every primary key `PRIMARY`, and a `ForeignKey` as `DROP FOREIGN KEY`, as MariaDB's `DROP CONSTRAINT` keeps a foreign key in a statement that copies the table; refuses a change to a column, or its drop, beside its rename, a `CHECK` added by the name of a foreign key given to `dropConstraint()`, a foreign key added by the name of one the statement drops by its name alone, and a rename of the table beside any other operation, to which MariaDB can lose the table's foreign keys, and gives each a statement of its own in `renderStatements()`, the table's rename last; refuses a constraint added `NOT VALID`, and the validation of one; refuses a rename of the table under `LOCK=NONE`, `LOCK=SHARED` or `ALGORITHM=COPY`, and a constraint dropped by its name under the last; refuses a comment past 2048 characters or with a character beyond U+FFFF, and TRUNCATE's `RESTART IDENTITY`, `CONTINUE IDENTITY`, `CASCADE` and `RESTRICT` |
| `UniqueKeyRenderer` | refuses `NULLS [NOT] DISTINCT` |
| `UpdateRenderer` | writes `FROM` as a multi-table UPDATE, `UPDATE t AS x, s SET x.a = …`, each column set qualified by the target, and refuses `ORDER BY` and `RETURNING` there; refuses `RETURNING` on an UPDATE of one table before 13.0 |
| `UuidInputExpressionRenderer` | converts the text UUID to bytes with `UNHEX(REPLACE(…, '-', ''))`; the dialect's `checkUuid()` refuses a text that is not one |
| `UuidOutputExpressionRenderer` | decodes the bytes with `HEX()` and restores the hyphens, keeping the alias, or the column's own name, after the call |
| `ViewRenderer` | refuses `CREATE TEMPORARY VIEW` |
| `WindowRenderer` | refuses a `GROUPS` frame, naming the `DENSE_RANK()` form that frames the same rows |

Where a version brings a feature, the renderer asks the dialect, which answers for the version it is
given, so one renderer serves every version. `MariaDbDialect` also overrides `unboundedLimit()` and
`columnType()`, which gives `DataType::Uuid` a `BINARY(16)` or a `UUID`.

### PostgreSQL

`PostgresDialect` wires these in, from `Rak200\SqlBuilder\Dialect\Postgres\Renderer\`:

| Renderer | What it changes |
|----------|-----------------|
| `BinaryExpressionRenderer` | spells `Binary::Regexp` as `~`, PostgreSQL's regular-expression match |
| `ColumnRenderer` | renders `autoIncrement()` as an identity column, `NOT NULL` and without a `DEFAULT`; refuses a virtual generated column as a primary key; refuses `ON UPDATE CURRENT_TIMESTAMP`, and a comment, which takes a `COMMENT ON` of its own |
| `ConcatExpressionRenderer` | casts the first part to `TEXT`, as PostgreSQL concatenates no two operands of which neither is text |
| `DeleteRenderer` | refuses `ORDER BY` and `LIMIT`, which PostgreSQL's DELETE has no form of |
| `ExtractExpressionRenderer` | rounds the second down, `FLOOR(EXTRACT(SECOND FROM x))`, to the whole second the other engines give |
| `IndexRenderer` | writes the table's schema before the index's name on DROP, which names no table; refuses an index inside CREATE or ALTER TABLE, which PostgreSQL has no syntax for, and a concurrent DROP INDEX with `CASCADE` |
| `InsertRenderer` | refuses `ON DUPLICATE KEY UPDATE`, where `onConflict()` is the PostgreSQL form, and `DO UPDATE` without a conflict target, its columns or a constraint |
| `LikeExpressionRenderer` | spells a match that ignores case `ILIKE` |
| `NextValueExpressionRenderer` | writes `nextval('name')`, as PostgreSQL has no `NEXT VALUE FOR` |
| `RegexpExpressionRenderer` | spells `Expr::regexp()` as `~`, and as `~*` where it ignores case |
| `SelectRenderer` | refuses a lock on a query with `GROUP BY`, `HAVING`, `DISTINCT` or `DISTINCT ON` |
| `SequenceRenderer` | writes `noCache()` as `CACHE 1`, as PostgreSQL has no `NO CACHE` |
| `PrivilegeRenderer` | refuses the privileges to define a table, and a host in a user's name |
| `SetRenderer` | refuses an operand that locks its rows |
| `StringAggExpressionRenderer` | casts the value to `TEXT`, the one type PostgreSQL's `STRING_AGG()` takes |
| `TableRenderer` | refuses a rename beside another operation, and gives it, and each index added or dropped, a statement of its own in `renderStatements()`; refuses the validation of a constraint beside any operation but another, and gives the validations beside each other a statement of their own there; refuses a schema in a table's new name, and `lock()` and `algorithm()`; refuses a comment, and gives each a `COMMENT ON` there; translates `MODIFY COLUMN` into `ALTER COLUMN`, with a `USING` for a column that becomes of an enumerated type, and a generated column's into `SET EXPRESSION`, keeping an identity that the change says was one, leaving out a type or an expression that it says stays the same, and refusing a column that it says was written, stored or virtual and becomes another; gives a change of type and one of a generated column's expression an ALTER TABLE each in `renderStatements()` |
| `UpdateRenderer` | refuses `ORDER BY` and `LIMIT`, which PostgreSQL's UPDATE has no form of |
| `UuidInputExpressionRenderer` | casts a literal or a placeholder with `::uuid` |
| `ViewRenderer` | refuses `CREATE VIEW IF NOT EXISTS`, where `orReplace()` is the PostgreSQL form |

`PostgresDialect` also overrides `quoteIdentifier()`, `quoteSingleIdentifier()`, `quoteValue()`,
`dateTimeLiteral()`, `unboundedLimit()` and `columnType()`. It reads JSON through the default
renderers, which write PostgreSQL's forms on `jsonb`.

### SQLite

`SqliteDialect` wires these in, from `Rak200\SqlBuilder\Dialect\Sqlite\Renderer\`:

| Renderer | What it changes |
|----------|-----------------|
| `BinaryExpressionRenderer` | spells `IS NOT DISTINCT FROM` as `IS`, and `IS DISTINCT FROM` as `IS NOT` |
| `CastExpressionRenderer` | converts to a date or a time with `DATE()`, `DATETIME()` and `TIME()`, and names the other types `INTEGER`, `REAL` and `TEXT` |
| `ColumnRenderer` | renders `autoIncrement()` as `AUTOINCREMENT`, and refuses it on a column that is not the whole primary key or that has a default; puts a default that is not a literal in parentheses; refuses a primary key on a generated column, `ON UPDATE CURRENT_TIMESTAMP`, and a comment |
| `DateAddExpressionRenderer` | moves the date with `DATETIME()`, and steps a move by months or years back to the last day of the month it would pass |
| `DeleteRenderer` | writes `USING` as `WHERE EXISTS (SELECT 1 FROM …)` around the WHERE, through its `renderUsing()` and `renderWhere()`; refuses `ORDER BY` and `LIMIT` |
| `EnumTypeRenderer` | refuses every statement of an enumerated type, as SQLite has none |
| `ExtractExpressionRenderer` | reads the part with `STRFTIME()`, cast to an integer |
| `ForeignKeyRenderer` | refuses a parent table named with a schema |
| `GroupingExpressionRenderer` | refuses `ROLLUP`, `CUBE` and `GROUPING SETS` |
| `IndexRenderer` | moves the table's schema to the index name, and refuses DROP INDEX's `CASCADE`; writes nothing for `BTree`; refuses an index inside CREATE or ALTER TABLE, a NULLs placement on a key, any other method, `INCLUDE` and `concurrently()` |
| `InsertRenderer` | gives an INSERT … SELECT that has `ON CONFLICT` a `WHERE TRUE` when the SELECT has no WHERE; refuses `ON DUPLICATE KEY UPDATE`, a constraint as the conflict target, and an upsert after `DEFAULT VALUES` |
| `JoinRenderer` | refuses a `LATERAL` join |
| `JsonContainsExpressionRenderer` | searches with `json_each()`, as SQLite has no containment operator, testing each element's type beside its value |
| `JsonExpressionRenderer` | reads a path with `doc -> '$."key"[0]'`; refuses a key that holds a double quote, which SQLite 3.46 and earlier never find |
| `JsonLengthExpressionRenderer` | tests for an array with `json_type()` before `json_array_length()`, which gives 0 for anything else |
| `JsonTextExpressionRenderer` | reads only a string with `->>`, and any other value as the JSON text `->` gives, which keeps a number as the document writes it |
| `MergeRenderer` | refuses MERGE |
| `NextValueExpressionRenderer` | refuses `nextVal()`, as SQLite has no sequences |
| `RandomExpressionRenderer` | scales `RANDOM()`, a 64-bit integer, to the range from 0 to 1 the other engines give |
| `RegexpExpressionRenderer` | refuses a `regexp()` that ignores case, which only the application's `regexp()` function can express |
| `SchemaRenderer` | refuses CREATE, ALTER and DROP SCHEMA, since a schema there is an attached database |
| `PrivilegeRenderer` | refuses GRANT and REVOKE, since there are no users |
| `SelectRenderer` | refuses every lock, as SQLite has no row locks, and `DISTINCT ON` |
| `SequenceRenderer` | refuses every sequence statement |
| `SetRenderer` | renders each operand bare, and one with a `WITH`, `ORDER BY`, `LIMIT` or `OFFSET` as `SELECT * FROM (…)`; leaves the running result without parentheses before an `INTERSECT`, as SQLite already evaluates a chain left to right; refuses `EXCEPT ALL` and `INTERSECT ALL` |
| `StringAggExpressionRenderer` | writes `GROUP_CONCAT(x, ', ' ORDER BY …)` |
| `TableRenderer` | makes the columns of a primary key `NOT NULL` and moves a one-column key onto its auto-increment column; renders TRUNCATE as `DELETE FROM`; refuses more than one ALTER operation, and gives each, and each index added or dropped, a statement of its own in `renderStatements()`; refuses `MODIFY COLUMN`, `ADD`, `DROP` and `VALIDATE CONSTRAINT`, `lock()` and `algorithm()`, an added primary key, a new name with a schema, a comment, TRUNCATE's `RESTART IDENTITY`, and `CASCADE` and `RESTRICT` on DROP and TRUNCATE |
| `UnaryExpressionRenderer` | refuses `ANY`, `SOME` and `ALL` |
| `UniqueKeyRenderer` | refuses `NULLS [NOT] DISTINCT` |
| `UpdateRenderer` | refuses `ORDER BY` and `LIMIT` |
| `ViewRenderer` | refuses `orReplace()`, `WITH CHECK OPTION`, and DROP VIEW's `CASCADE` and `RESTRICT` |

**A table splits into statements through six protected steps** of the default `TableRenderer`:
`indexesApart()`, whether an index is a `CREATE INDEX` of its own, `commentsApart()`, whether a
comment is a `COMMENT ON` of its own, and `standsAlone()`, whether an ALTER TABLE operation is the
only one of its statement, which PostgreSQL's and SQLite's override; `apartFrom()`, whether an
operation starts the next ALTER TABLE, given the operations queued before it in the current one, which
PostgreSQL's and MariaDB's override; `inOrder()`, the operations in the order the statements run
them, which MariaDB's overrides; and `renderAlterTables()`, the statements of the operations that the
others leave in one ALTER TABLE, which PostgreSQL's overrides to put the changes of type ahead of the
expressions. `renderStatements()` reads all six, and renders each part of a table as `render()` does,
so a statement it splits off is refused where `toSql()` would refuse it.

**An index dropped in ALTER TABLE renders through `renderIndexDrop()`**, which writes
`DROP INDEX [IF EXISTS] name`, refuses `CASCADE`, which MariaDB rejects on a `DROP INDEX` inside
ALTER TABLE as it does not on a `DROP COLUMN`, and checks that the index given belongs to the table. PostgreSQL's and SQLite's
override it to refuse the drop, as `indexesApart()` has `renderStatements()` give it a `DROP INDEX`
of its own, through the dialect's index renderer.

**A constraint's `NOT VALID` renders in the `ADD CONSTRAINT` of the default `TableRenderer`**, after
the constraint, whose own renderer leaves it out: `isNotValid()` says whether the constraint asks for
it, which MariaDB's reads to refuse one.

**The `lock()` and the `algorithm()` of an ALTER TABLE render last in the default `TableRenderer`**, after
its operations, as MariaDB takes `ALGORITHM` and `LOCK`. `renderStatements()` gives them to every ALTER
TABLE it splits off. `checkClauses()` refuses them where the engine has neither, which PostgreSQL's and
SQLite's override it to do. `renderStatements()` asks it before it splits, as an index or a comment alone
becomes a statement that is no ALTER TABLE.

**A comment renders through `renderComment()`** of the default `ColumnRenderer` and `TableRenderer`,
which write MariaDB's `COMMENT 'text'`, last in a column's definition and as a table option.
MariaDB's override both to refuse a comment it would not keep as written; PostgreSQL's and SQLite's
override both to refuse one, PostgreSQL's because `renderStatements()` gives it a `COMMENT ON`
instead.

**A table's character set renders through `TableRenderer::renderCharset()`**, which writes MariaDB's
`CHARACTER SET name COLLATE name` before the comment, and which PostgreSQL's and SQLite's override to
refuse. MariaDB's `inOrder()` puts a change of it before every other operation.

`SqliteDialect` also overrides `quoteValue()` and `columnType()`. Five default renderers keep each
step it changes in a protected method of its own: `SelectRenderer::renderLock()`, which MariaDB's
and PostgreSQL's override too, beside `renderLockStrength()` and `renderDistinct()`, which MariaDB's
overrides too, `SetRenderer::renderOperand()`,
`renderSetOperand()`, `renderRunningResult()` and `renderOperator()`, which MariaDB's overrides too,
`InsertRenderer::renderSource()`, `ColumnRenderer::renderDefault()`, and
`IndexRenderer::renderName()` and `renderTable()`.

**A column's nullability renders through `ColumnRenderer::renderNullability()`**, which writes
`NOT NULL` on a primary key, whatever the column declares. PostgreSQL's overrides it to write
`NOT NULL` on an identity column too.

**A generated column renders through `ColumnRenderer::renderGenerated()`**, which writes
`GENERATED ALWAYS AS (expr) STORED` or `VIRTUAL` after the nullability. MariaDB's, PostgreSQL's and
SQLite's override it to refuse what their engine has no form of, and MariaDB's overrides
`renderNullability()` too, to write nothing beside one. `render()` refuses a default, an
auto-increment or an `ON UPDATE` beside a generated column on every dialect, as every engine rejects
each.

**`ON UPDATE CURRENT_TIMESTAMP` renders through `ColumnRenderer::renderOnUpdate()`**, which refuses it
on a type that is not a date and time. PostgreSQL's and SQLite's override it to refuse it.

**An index renders each part through one step**, which `IndexRenderer::renderCreate()` and the
public `renderDefinition()`, the index inside its table, share: `renderKey()`, which reads an
expression through `renderKeyExpression()`, and `renderMethod()`, `renderInclude()` and
`renderWhere()`. MariaDB's and SQLite's override them to refuse what their engine has no form of,
so that a part is refused alike in `CREATE INDEX` and inside a table. `renderConcurrently()` writes
`CONCURRENTLY` on CREATE and DROP INDEX, and SQLite's overrides it to refuse it. A dialect whose
engine has no index inside a table refuses it in `renderDefinition()`, as PostgreSQL's and
SQLite's do; `TableRenderer::renderIndexDefinition()` checks that the index can be part of the table,
and then hands it to `Dialect::renderIndexDefinition()`.

The function renderers share one shape. Each default renderer appends the alias in `render()` and
writes the call in a protected step, which is all an engine's renderer overrides:
`ConcatExpressionRenderer::renderConcat()`, `CastExpressionRenderer::renderCast()` and `typeName()`,
`RandomExpressionRenderer::renderRandom()`, `ExtractExpressionRenderer::renderExtract()`,
`DateAddExpressionRenderer::renderDateAdd()`, `StringAggExpressionRenderer::renderAggregate()` and
`renderValue()`, beside `renderOrderBy()` and `renderFilter()`, and
`FunctionExpressionRenderer::renderCall()`.

The JSON renderers have the same shape: `JsonExpressionRenderer::renderJson()`,
`JsonTextExpressionRenderer::renderText()`, `JsonLengthExpressionRenderer::renderLength()` and
`JsonContainsExpressionRenderer::renderContains()`. `JsonHasKeyExpressionRenderer` writes the JSON
its dialect renders, with `IS NOT NULL`, and has no step of its own. A renderer reads the path in the
SQL/JSON path language from `Json::jsonPath()`, and the scalar searched for as JSON text from
`JsonContains::jsonValue()`. **A step that writes the JSON more than once renders it once for each
place**, in the order the places are written, so that a value in it binds once for each placeholder.

[↑ Back to top](#)

## Writing a renderer

1. Extend the default renderer for the component, under `src/Dialect/<Vendor>/Renderer/`.
2. Override only what differs. Where a default renderer splits its work into protected methods —
   `InsertRenderer` has one per clause — an override is usually one method. To refuse a feature,
   throw `UnsupportedFeatureException` from it. Where a version brings it, ask
   `$this->dialect->supports()`, and throw `UnsupportedFeatureException::forVersion()`, whose
   message names the version that brings the feature and the dialect's own.
3. Override the accessor on your dialect to return the new renderer, keeping the cache the default
   uses:

   ```php
   final class MyDialect extends DefaultDialect
   {
       protected function insertRenderer(): InsertRenderer
       {
           return $this->insertRenderer ??= new My\Renderer\InsertRenderer($this);
       }
   }
   ```

4. Render nested parts through `$this->dialect`, never through a renderer of your own: that keeps a
   subclass of your dialect in charge of them.

[Dialects](dialects.md#writing-a-new-dialect) lists the rest of a new dialect: quoting, tests and
DSN registration.

[↑ Back to top](#)
