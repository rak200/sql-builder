# Architecture

Why `rak200/sql-builder` is shaped the way it is. The reference for *what* each class does is
[`docs/`](docs/README.md); this is the half a consumer needs in order to judge whether the library
fits, and to understand the choices that are visible from outside it.

## Builders hold state, dialects render

**A builder never writes SQL.** `Select`, `Table`, `Expr` and the rest carry state, validate it,
and offer the fluent methods that change it. A `Dialect` turns that state into SQL. That split is
what keeps one builder portable across engines: a difference between MariaDB and PostgreSQL is a
change in a dialect, never a branch in a builder.

**State is public to read and private to write.** Builder properties use PHP 8.4's asymmetric
visibility: `public private(set)` for state the fluent methods change, and `public readonly` for
value objects fixed at construction. A renderer, in this library or in a consumer's dialect, reads
`$component->columns` directly, while a caller still goes through the methods that validate.

**`clone` copies a builder with its lists.** `Select`, `Set` and `Table` keep their lists in
collection objects, which PHP's clone shares, so each clones them in `__clone()`. A copy can then
change without changing the builder it came from, which is what deriving a count query and a page
query from one definition needs.

**`__toString()` renders in the default dialect, and `toSql(Dialect)` renders in any.** The default
is a process-wide singleton, `Dialect::default()`, so casting a builder to a string needs no setup.
Targeting an engine is opt-in and per call, and `Dialect::fromPdo()` picks the dialect from the
connection PDO opens, at its server's version.

## One renderer per component, composed by the dialect

**Every renderable component has a renderer class of its own.** `DefaultDialect` composes them
through one protected accessor each, and a dialect for another engine overrides only the accessors
whose component renders differently there. [`docs/renderers.md`](docs/renderers.md) lists the ones
MariaDB, PostgreSQL and SQLite swap.

**A renderer renders nested parts through its dialect, never through another renderer**, and
`renderExpression()` sends any expression to its renderer by type. A statement therefore renders in
one dialect however deep it nests, and a subclass of a dialect keeps control of every part it
overrides. The default dialect's `__clone()` drops its cached renderers for the same reason:
`withBinder()` returns a clone, and the clone's renderers must belong to it.

## Three ways a dialect deviates

- **It refuses.** A feature the engine lacks raises `UnsupportedFeatureException` at render time,
  not when the builder method is called, because a builder does not know which dialect will render
  it. PostgreSQL refuses `ON DUPLICATE KEY UPDATE`, and MariaDB refuses MERGE.
- **It changes a primitive.** Quoting belongs to the dialect, not to a renderer: `quoteIdentifier()`,
  `quoteSingleIdentifier()` and `quoteValue()` are overridden on the dialect, and every renderer that
  calls them follows. SQLite's dialect keeps the default's backticks, though SQLite reads the standard
  double quotes: SQLite takes a double-quoted name that matches no column for a string, so a
  misspelled column would compare as a constant instead of failing.
- **It simulates.** MariaDB has no schema namespace inside a database, because `SCHEMA` there is a
  `DATABASE`. Its dialect flattens `schema.table` to `schema_table` through `resolveTableName()` and
  `resolveColumnReference()`, and refuses the schema DDL that would create, drop or rename a
  database. `SchemaNames::Database` writes the name as it is, for a table in a database of its own, and
  the DDL stays refused: MariaDB's `DROP SCHEMA` takes every table with it, where PostgreSQL's refuses
  a schema that is not empty. UUIDs are simulated too: stored as `BINARY(16)`, and converted at the
  value and projection boundaries with `UNHEX()` and `HEX()`, since `UUID_TO_BIN()` and
  `BIN_TO_UUID()` are MySQL's and MariaDB has neither. `UNHEX()` gives NULL or other bytes for a text
  that is not a UUID, and no error, so the dialect refuses such a text itself; PostgreSQL's leaves that
  to its server. `UuidStorage::Native` keeps them in the `UUID` type MariaDB has had since 10.7. The bytes
  stay the default: the SQL for that type cannot write to a `BINARY(16)` column that exists, and the
  bytes hold every id and sort as PostgreSQL's UUIDs do, where the type refuses some of version 8 and
  sorts versions 1 to 5 its own way.

**A dialect renders for one version of its engine, and a version is a value, not a class.** Each
dialect answers, for every `Feature`, whether it renders it in every version, in none, or from one;
`supports()` compares that version with the one the dialect was given, and the renderer of a
feature a version brought asks it before rendering. A class per version would multiply with every
release that brings one feature, and would give a server between two of them the features of the
older.

**A dialect has an oldest version, and it is the one the tests run on.** `MariaDbDialect` starts at
12.3 and `PostgresDialect` at 18. The pipeline runs one server of each engine, so a dialect that took
an older version would promise what no run checks, and each version it took would cost a condition in
a renderer, a case in the tests and a note in the documentation for as long as it stayed. Raising the
oldest version is a breaking change: it drops the conditions with the servers they were for.

**An older version is refused as the dialect is built, not where a feature needs it.** Nothing the
dialect renders is run on such a server, so none of it can be promised there, however plain the
statement. `fromPdo()` asks the server, so an application finds out as it connects, not at the first
statement that fails.

**A dialect with no version renders for the oldest.** Assuming the newest instead would render
statements that fail on every older server with a syntax error, and refusing all that any version
brought would refuse what every server the dialect takes does run. `fromPdo()` gives a dialect the
server's version, but for MySQL's, which says nothing about MariaDB's features. `fromDsn()` reads the
version from the DSN's query string, and it falls back to the default dialect rather than refusing a
DSN it does not recognise. `SqliteDialect` gates nothing on its version: it renders for SQLite 3.39
and later, and an older SQLite rejects what it lacks with an error of its own rather than running
something else.

**A refusal reads what the builder holds, and the engine reports the rest.** PostgreSQL rejects a
lock on a query with GROUP BY or DISTINCT, which its dialect refuses, and beside an aggregate, which
it does not: an aggregate is a function, and nothing in a function's name says whether it aggregates.
A partial check would read as complete, so the documentation names what PostgreSQL reports itself.
An index's method is the same case: whether a method takes a column depends on the column's type,
which an `Index` does not hold, so PostgreSQL reports a unique or a sorted hash index as it reports a
GIN index on a type with no operator class for it. A generated column is both cases. A `Column` holds
whether it is generated, stored and a primary key, so a dialect refuses a primary key that its engine
makes no such column. A `modifyColumn()` given `from` holds what the column was too, so the PostgreSQL
dialect refuses to make a virtual column stored, which PostgreSQL runs without an error and does not
do. An index on a virtual column, which PostgreSQL rejects, a `PrimaryKey` constraint that names a
generated column, and an expression that PostgreSQL holds not to be immutable are the engine's to
report: an index and a constraint name columns they do not hold, and nothing in a function's name
says whether it is immutable. A comment holds its whole text, so the MariaDB dialect refuses one that
MariaDB would not keep as written: past its length, which it cuts short outside strict mode, or with
a character beyond U+FFFF, which the utf8mb3 it keeps comments in has none of, and which it writes as
`?` without a warning.

**What a version brought is refused below it, never rewritten.** MariaDB 12.3 has no `RETURNING` on
UPDATE, and an UPDATE followed by a SELECT is not the same: by the UPDATE's own condition, the SELECT
misses every row that the UPDATE made fail it, and outside a transaction another session can change
the rows between the two.

## Prepared statements bind through a clone

**`prepare()` renders through a clone of the dialect with a binder attached**, so the default
singleton is never mutated, and values become placeholders instead of inlined literals.

**Every placeholder is `?`, on every dialect**, and PDO rewrites it into each driver's form, which on
PostgreSQL is `$1`, `$2`, … `?` is the one placeholder every supported engine binds in either prepare
mode. A `$N` written by the library itself is text PDO passes through, so PostgreSQL receives a
placeholder with no value; a named placeholder used twice fails on MariaDB under native prepares;
and named and positional placeholders in one statement fail on MariaDB and PostgreSQL and bind the
wrong values on SQLite. So the reuse of a key happens in the library rather than in the SQL: each
appearance is a `?` of its own carrying the key's first value, the statement records where each key
landed, and `PreparedStatement::bind()` rebinds them together. [`docs/prepared-statements.md`](docs/prepared-statements.md)
has the table.

**The statement knows where each placeholder sits, from marks the binder writes while it renders.**
A search for `?` in the finished SQL cannot tell a placeholder from a question mark inside a quoted
value, an identifier, a comment or PDO's `??`, and no renderer knows where its piece will land in the
whole. So under `prepare()` each placeholder and each literal question mark is first written as a
mark carrying a random part, and once the SQL is finished the binder turns each back into its `?` or
`??` and records where it sits, which is where `PreparedStatement::toDebugSql()` writes the values.
A mark out of the order its value was bound in, repeated or missing fails the `prepare()`: a
renderer moved, copied or dropped a piece, and the values would bind to the wrong placeholders.

## A builder renders one statement

**A table renders as a single statement, its indexes included.** Inside `CREATE TABLE` and
`ALTER TABLE ... ADD`, an index is `[UNIQUE] INDEX name (keys)`, which MariaDB accepts, rendered by
the dialect's index renderer as its `CREATE INDEX` is, so that a part of an index is refused alike
in both. PostgreSQL and SQLite have no such syntax, so their dialects refuse an index there and point
at `Table::toStatements()`, which renders the index as a statement of its own. An index created with
its table is as new as the table, so `concurrently()` writes nothing in either form: PostgreSQL
refuses `CONCURRENTLY` inside a transaction, and a table and its indexes are often created in one.

**A comment is part of its table in the same way.** MariaDB takes one inside `CREATE TABLE` and
`ALTER TABLE`, and PostgreSQL only in a `COMMENT ON` of its own, so its dialect refuses one there and
`Table::toStatements()` gives it that statement, after the one that defines what it describes. A
comment never splits an `ALTER TABLE`: its statement follows the one that holds its operation, which
goes on taking the operations after it, as PostgreSQL can write the table again for each `ALTER TABLE`
that changes a type. `modifyColumn()` leaves a comment it does not restate to each engine: MariaDB's
`MODIFY COLUMN` drops it, and PostgreSQL keeps it, as no statement names it. Dropping it there would
take a `COMMENT ON` that `toSql()` has no room for, so the two renderings of one ALTER TABLE would
do different things.

**A column's `UNSIGNED`, character set and collation are part of its type.** `Dialect::columnType()`
writes them, so a definition and PostgreSQL's `ALTER COLUMN … TYPE` read one text, and a change of the
collation alone is a change of the type, which is how PostgreSQL makes it. Each is refused on a type
that has none, on every dialect, because MariaDB takes some there without a word: it drops a collation
from a number, and makes a `BLOB` a `TEXT` by it.

**An `Enum` and a `Set` are refused where the engine has neither, and not emulated.** A `VARCHAR` with a
`CHECK` would hold the same values, but the column would sort as text, and a changed list would drop one
constraint and add another by a name the caller never gave. So the refusal names the `VarChar` and the
`Check`, which the caller can write for every engine.

**PostgreSQL's enumerated type is a builder beside `Table`, and a column names the type it is of.** The
type outlives the table, and other tables can use it, so a table that created it would own what is not
its own, by a name the caller never gave. That is why an `Enum` that names no type is refused there. A
column holds both the values and the name, and each engine reads one of them, so one definition serves
both. Nothing compares the values of the column with those of the type, as no builder sees the other. So
where the list changes, `Schema::diff()` gives MariaDB's change, and the caller gives PostgreSQL's
`ALTER TYPE`.

**The `USING` of an enumerated type is the only one the builder writes.** PostgreSQL wants one wherever it
casts nothing by itself, and only the caller knows what most of them should say. This one always says the
same: the text of what the column held, as a value of the type.

**On PostgreSQL a changed column leaves out what stays the same only where writing it costs
something.** `modifyColumn()` redefines a column whole, so that it ends as its new definition says
whatever it was, and `from`, which the caller gives, can be out of date. So the nullability and the
default are always written, as PostgreSQL reads no row for one that stays the same. For the same type
it does the work of a change, which it refuses under a view, and for the same expression of a stored
column it writes the table again. Those two, and the `ALTER TABLE` of a column whose comment alone
changes, are left out on the word of `from`, as `reverse()` takes it. Each compares as the dialect
writes it, so two types PostgreSQL gives one name are one. A `from` the dialect refuses to write, such
as an `INT(11)`, says nothing and refuses nothing: the change is written whole.

**A constraint is added `NOT VALID` by the statement, and not by the constraint.** The words say how
`ALTER TABLE` adds a constraint, which is the same one with them and without. So the table's renderer
writes them, and the constraint's own SQL leaves them out. `CREATE TABLE` then ignores `notValid()` with
no rule of its own, and `Schema::diff()`, which compares what each constraint renders, finds no
difference between two that differ in nothing else.

**PostgreSQL's dialect keeps a validation apart, although PostgreSQL takes it beside other
operations.** Alone, a `VALIDATE CONSTRAINT` lets the table be written while it reads every row, which
is all it is for. Beside another operation it reads them under that one's lock: the statement runs, does
what `notValid()` is there to avoid, and says nothing. So `toSql()` refuses it, as it refuses what the
engine rejects, and `toStatements()` starts an `ALTER TABLE` at it. Validations share one, as they take
the same lock, and PostgreSQL reads the table once for all its `CHECK`s. A transaction undoes the split,
as it keeps every lock until it ends, and it belongs to what runs the statements, so
[DDL](docs/ddl.md#adding-to-a-table-in-use--notvalid) asks for two.

**On PostgreSQL a change of type and one of a generated column's expression are two statements, although
one often runs.** One fails, with an internal error, where the column whose type changes has an index
or a constraint, and a builder does not see what a table has. So `toStatements()` splits them all,
which can write a table twice where once would do, and `toSql()` renders the one it is asked for. The
second statement starts where PostgreSQL's own order for the changes of one `ALTER TABLE` reaches the
expressions, and not where the queue does: drops, types and added columns, then expressions, then
constraints. So the two leave what the one would, a constraint queued ahead of an expression meets its
values, and one `ALTER TABLE` never becomes more than two.

**`lock()` and `algorithm()` are the `ALTER TABLE`'s, so every statement it splits into carries them.**
They say what the caller allows the change to cost, and a statement split off without them could cost
what the caller ruled out. So a dialect whose engine has neither clause refuses them before it splits,
where an index or a comment alone would leave no `ALTER TABLE` to refuse them.

**What a change costs is MariaDB's to say, and the dialect refuses only what MariaDB says too late, or
not at all.** The cost depends on the table, on the version and on the session, which a builder does not
hold, and MariaDB refuses a statement before it changes anything. It says so too late for a table's
rename under `LOCK=NONE`: the rename runs last, once the statements ahead of it have changed the table.
And it says nothing under `ALGORITHM=COPY`, where it loses the foreign keys of a table it renames, and
keeps one that `DROP CONSTRAINT` names. The dialect refuses these before anything runs. A foreign key
dropped and added again in two statements stays MariaDB's to refuse, although it may refuse the second:
whether it does depends on the session's `foreign_key_checks`.

## A whole statement has a type

**`Statement` is the type of every builder of a whole statement, for code that receives one it did not
build.** It renders for the dialect that code has, which `ExpressionInterface` cannot promise: that is
PHP's `Stringable`, which every fragment shares, and a cast to a string renders in the default dialect,
no engine's own. Declaring `toSql()` there instead would break every expression a consumer wrote, and a
column definition would still pass for something a server runs.

**Every statement has `toStatements()`, though only a table and a revoke ever give more than one.** A
caller that has to know which builders split keeps a list of them, and the list is wrong the day another
one does.

**`prepare()` is on a type of its own, `PreparableStatement`, which the DML builders are and the DDL
ones are not.** PostgreSQL and SQLite bind no value in a definition, and MariaDB binds one in a
column's default and not in its comment, so a table with a `prepare()` would bind on one engine what
the next rejects.

**Raw SQL has no type here.** `Expr::raw()` and `Expr::sql()` hold a fragment as often as a statement,
and only whoever writes the text knows which. So it is theirs to say, in a class of their own that
implements `Statement`, as [Statements](docs/statements.md#a-statement-of-your-own) shows.

## A statement reverses from what it holds

**`reverse()` undoes what a builder holds the definition of, and refuses the rest.** A `CREATE`
holds everything its `DROP` needs, and an `ALTER TABLE` operation holds its opposite where it was
given the definition: an added column holds the column, while a column dropped by its name holds
only the name. So a reverse is derived from the statement alone, never from the database, and a
statement only the database could undo is refused with an `IrreversibleException` before anything
renders: a drop by name, a `DROP TABLE`, or `modifyColumn()` given no `from`, which holds a column
as it will be and not as it was. Reading the old definition from the catalog would make `reverse()`
a query, and the library runs none.

**A grant is reversed and a revoke is not**, as the two are wrong in opposite directions. Neither
holds what the user had before. The revoke that undoes a grant can take a privilege too many, which
the user then misses; the grant that undid a revoke could give one nobody had, which nobody notices.

**The revoke that undoes a grant takes its grant option, and what the user passed on only when told to.**
MariaDB keeps the option once the privileges are gone, and it would pass on whatever the user is given
there later, so the revoke takes both, in two statements where MariaDB has no single one for them.
PostgreSQL refuses a revoke of a privilege that was passed on, and the reverse leaves it to: what the user
gave others is not what the grant gave, and whoever wants it taken as well asks for `cascade()`.

**A privilege that one engine lacks is refused, not swapped for a wider one.** MariaDB takes a sequence's
next value with `SELECT` and `INSERT`, which also set it, and PostgreSQL with `USAGE`, which does not. A
dialect that wrote the one for the other would open more than the grant reads. The refusal names what the
engine has, and the choice is made where the grant is written.

**There is no type for a migration.** A list of statements is undone by each one's reverse, the last
first, which is one line for whoever holds the list. The rest of a migration is about running it: its
name, its order, its transaction and the record of its having run, and the library runs nothing. A
base class would also settle what a migration holds, a list of `Reversible`, where a runner needs
more: the dialect, to choose a step by `supports()`, the rows a step writes, and SQL written for one
engine. What a runner can promise differs by engine as well: PostgreSQL and SQLite roll DDL back in a
transaction, and MariaDB commits each statement, so a migration that fails there stops partway.

**A reverse undoes the statement, not what the engine did beside it.** MariaDB gives a foreign key an
index and keeps it once the key is dropped, every engine adds a column back at the end of its table,
and MariaDB and PostgreSQL drop an index with its column. The reverse brings back what the statement
holds, and [Migrations](docs/migrations.md#on-each-engine) says what each engine leaves different.

**A validation reverses to itself.** No statement takes one back, and none is missed, as the constraint
binds the rows to come the same before it and after. Validated again, a valid constraint costs no read.
Refusing the reverse, as a drop by its name is refused one, would refuse the whole `ALTER TABLE`, and
the whole list it is in, for the one step that changes no definition.

**A reverse keeps the lock and the algorithm of what it undoes.** Undoing a change can take work that
making it did not, as narrowing a column back does on MariaDB. Without the clauses, the way back would
copy or lock a table that the way forward was not allowed to, and nothing would say so. With them,
MariaDB refuses it before it changes anything, and whoever accepts the cost gives the reverse a clause of
its own.

**A drop given the definition renders by the constraint's kind.** MariaDB names every primary key
`PRIMARY`, and its `DROP CONSTRAINT` keeps a foreign key, still enforced and without a word, in an
`ALTER TABLE` that copies the table, so its dialect drops the one with `DROP PRIMARY KEY` and the
other with `DROP FOREIGN KEY`, which it can do only when the drop holds the constraint. A drop by
name renders as `DROP CONSTRAINT` on every dialect, as a name does not say what it names.

## A diff compares definitions, and guesses no rename

**`Schema::diff()` reads two definitions, never the database.** The table as it is comes from the
application, as a `Table::create()`, rather than from the catalog. Reading the catalog would make
the diff a query, and the library runs none. It would also mean reading each engine's description
of a table back into the builder's terms, which no two engines write alike. So a diff is as right as
its first definition: one that does not match the table gives an `ALTER TABLE` that fails, or that
changes what it did not mean to.

**A table's character set changes through its columns, and not through `CONVERT TO`.** MariaDB converts a
whole table with `CONVERT TO CHARACTER SET`, which also makes a `TEXT` a `MEDIUMTEXT` and overrides the
character set a column has of its own. The diff changes the table's default and redefines each column that
takes it, so each ends as its definition says. The MariaDB dialect puts the change of the default in the
first `ALTER TABLE`, as a column redefined before it would take the old one.

**A rename is given, never guessed.** A column that only the first definition has, beside one that
only the second has, may be one column renamed, or one dropped and another added. The two keep
different data, and nothing in the definitions tells them apart. A diff that guessed would one day
keep a column's data under the wrong name, or drop data it was meant to keep. So it drops and adds,
unless `renamedColumns` says the column was renamed.

**A diff holds what undoing it takes.** Each change it makes carries the definition as it was, as
`from`, so `reverse()` gives the diff back.

**Where an engine refuses two of a diff's operations in one statement, the dialect splits them.**
MariaDB refuses a change to a column beside its rename, and a `CHECK` that takes a foreign key's name
beside the key's drop. The diff orders its operations once, for
every engine, and `toStatements()` starts a new `ALTER TABLE` where MariaDB needs one. That keeps the
diff one description of the change, which each dialect renders as its engine takes it.

**On MariaDB a table is renamed last, alone, wherever its rename was queued.** MariaDB runs a rename
beside other operations, but where that `ALTER TABLE` copies the table it drops the table's foreign
keys, without a word. Which operations copy a table depends on the table, which the builder never
sees, so the dialect splits every rename off rather than keep a list of the operations that are
safe beside one. It goes after the others, not in its place between them, because they have to stay
in one statement: MariaDB refuses to drop an index that a foreign key needs, or the primary key of
an `AUTO_INCREMENT` column, without its replacement, and a diff drops before the rename and adds
after it. The others then run on the table by its old name, which is how MariaDB reads one
`ALTER TABLE` that renames it.

## A value is quoted or refused

**An inlined value is quoted only if the dialect knows what it is**: null, a bool, an int, a float,
a string or a `Stringable`. Anything else raises `InvalidArgumentException` naming its type, because
casting it to a string either fails or produces a literal that means something else, such as
`'Array'`. **A bound value is refused when it is an array**, for the same reason: no placeholder
carries a list, and PDO would bind the string `Array`.

**An inlined float keeps a decimal point or an exponent, and every digit it needs to read back as
itself.** PHP's string cast drops a zero fraction, so `2.0` became `2`, which PostgreSQL and SQLite
then divide by as an integer; it also stops at the `precision` setting's 14 digits, which writes
`0.1 + 0.2` as `0.3`. The literal is the shortest that reads back as the same double, which reads
neither setting nor the locale. INF and NAN have no literal that every engine reads, and are refused.

**A bound float keeps every digit too, without the decimal point a literal needs.** PDO has no type for
a float and rounds it to the digits of the `precision` setting, so the engine would store another value
than the one inlined, without an error. `PreparedStatement::bindTo()`, the one place that hands PDO a
value, therefore writes the text itself, and `$parameters` keeps the float for whoever reads it. A whole
one gets no `.0`, because PostgreSQL refuses `2.0` for an `INTEGER`. The price is a float that is only
nearly whole, such as `19.99 * 100`: PDO's rounding would make it an integer, and with every digit
PostgreSQL refuses it for an `INTEGER`, as it refuses any other fraction.

## A value predicate's second operand is a value

**`Expr::binary()` reads a plain string on either side as a column, and the value predicates,
`Expr::eq()` through `Expr::isNull()`, read their second operand as a value**, so
`Expr::eq('email', $input)` binds `$input` whatever it holds. Request data arrives as strings, and
on `binary()` a string that names a column compares that column with itself. The predicates are
factories over the same `Binary` expression, so every dialect renders them as it renders the
operators.

Three operators shape their right operand in the renderer, inline and in bind mode alike. `IS` and
`IS NOT` write a null or boolean as its keyword, because MariaDB and PostgreSQL reject `IS ?`; any
other operand still renders, since SQLite compares any two values with `IS`. `IN` and `NOT IN` take
a PHP array as a list, one placeholder per item, and render an empty one as `(1 = 0)` or `(1 = 1)`,
because only SQLite parses `IN ()`; the left operand is then not rendered at all, since a bound
value whose placeholder was dropped would shift every value after it. `BETWEEN` and `NOT BETWEEN`
take an `AND` of their bounds without its parentheses. The left operand always renders first: the
binder records placeholders in the order they render.

## An identifier is quoted as the text it holds

**A `.` separates the parts of a qualified name, each part is quoted on its own, and the quote
character inside a part is doubled**, which is the escape every supported engine reads:
`` a`b `` renders ``` `a``b` ``` and `a"b` renders `"a""b"` on PostgreSQL. A part that is exactly
`*` stays bare. So no name can end its own quoting, whatever reaches it, and a plain string operand,
which is a column reference, fails as an unknown column instead of becoming SQL.

The price is that a name arriving already quoted is quoted again: `` `id` `` names a column whose
name holds two backticks. The quoting used to collapse a doubled quote character to accept such a
name, and that collapse is what let a request string close its identifier and read another table
through a prepared statement with nothing bound.

**A dot that is part of a name is escaped, `\.`**, since PostgreSQL, MariaDB and SQLite all take a
table called `user.rule`. `Name` reads the parts for the whole library, and `Name::escape()` writes one
from any text. Three alternatives were left out. Reading a name that arrives already quoted would bring
back what the collapse let through. A type for a name would change the signature of every method that
takes one. Doubling the dot, as in `user..rule`, looks like a slip, and could not tell a part that ends
in a dot from the next one starting with it. The escape costs a name that held a backslash right before
a dot, or two backslashes in a row, which now reads otherwise; any other name reads as it did.

**An index's name is one identifier, a `.` in it included.** An index lives in its table's schema on
MariaDB, PostgreSQL and SQLite, so its name never carries one: `quoteSingleIdentifier()` quotes it
whole, `rep.ix` as `` `rep.ix` ``. It reads an escape too, so that a name can be written one way
everywhere. The schema comes from the index's table, and each dialect writes it where its engine
takes it: on the table in PostgreSQL's CREATE INDEX, before the index's name in its DROP INDEX and
in SQLite, and into the flattened table name on MariaDB.

## An alias renders where it is a projection

**An expression's alias renders only on an item of a select list or of a `RETURNING` list, or on an
expression rendered on its own.** `Dialect::renderProjection()` marks that expression while it
renders, and each renderer appends its component's alias only when the component is the one marked.
Nested inside it, as an operand, an argument, under `OVER`, or in `WHERE`, `HAVING`, `GROUP BY` and
`ORDER BY`, an alias is a syntax error on every supported engine, and the aggregates alias themselves
by default, so leaving the decision to each call site produced `SUM(amount) AS SUM OVER (…)`. The
mark is restored when a nested projection, such as a scalar subquery's select list, finishes.

`Expr::uuidColumn()` puts its alias on the column inside the UUID wrapper, and the wrapper's renderer
moves it outside, on every dialect, so it renders after the decoding on MariaDB and after the column
elsewhere. An alias on the wrapper itself takes its place. On MariaDB a column with neither keeps its
own name the same way, because a result column is otherwise named after its expression, and there the
expression is the decoding rather than the column.

## Dependencies

**`rak200/collections`** provides the typed `Vector` the builders keep their lists in, and
**`rak200/utils`** the string helpers the renderers assemble SQL with. `ExpressionInterface` extends
PHP's own `Stringable`, which is the whole of what an expression has to be.

**`ext-pdo` is suggested, not required.** The builder renders a statement and its values without it,
and only three methods reach PDO: `PreparedStatement::bindTo()` and `types()`, to bind through it,
and `Dialect::fromPdo()`, to read the engine and its version from a connection. A caller with a
`PDOStatement` or a `PDO` to pass already has the extension. Requiring it would refuse an install that runs its
statements another way. The dependency checker CI runs is told about `PDO` and `PDOStatement` in
`composer-require-checker.json`, as the coding standard asks of an extension kept in `suggest`.
