<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use PDO;
use Rak200\SqlBuilder\Common\Expression\Binary as BinaryExpression;
use Rak200\SqlBuilder\Common\Expression\CaseWhen as CaseExpression;
use Rak200\SqlBuilder\Common\Expression\Cast as CastExpression;
use Rak200\SqlBuilder\Common\Expression\Column as ColumnExpression;
use Rak200\SqlBuilder\Common\Expression\Concat as ConcatExpression;
use Rak200\SqlBuilder\Common\Expression\DateAdd as DateAddExpression;
use Rak200\SqlBuilder\Common\Expression\Excluded as ExcludedExpression;
use Rak200\SqlBuilder\Common\Expression\Exists as ExistsExpression;
use Rak200\SqlBuilder\Common\Expression\Extract as ExtractExpression;
use Rak200\SqlBuilder\Common\Expression\Func as FunctionExpression;
use Rak200\SqlBuilder\Common\Expression\Grouping as GroupingExpression;
use Rak200\SqlBuilder\Common\Expression\Json as JsonExpression;
use Rak200\SqlBuilder\Common\Expression\JsonContains as JsonContainsExpression;
use Rak200\SqlBuilder\Common\Expression\JsonHasKey as JsonHasKeyExpression;
use Rak200\SqlBuilder\Common\Expression\JsonLength as JsonLengthExpression;
use Rak200\SqlBuilder\Common\Expression\JsonText as JsonTextExpression;
use Rak200\SqlBuilder\Common\Expression\Like as LikeExpression;
use Rak200\SqlBuilder\Common\Expression\NextValue as NextValueExpression;
use Rak200\SqlBuilder\Common\Expression\Param as ParameterExpression;
use Rak200\SqlBuilder\Common\Expression\Random as RandomExpression;
use Rak200\SqlBuilder\Common\Expression\Raw as RawExpression;
use Rak200\SqlBuilder\Common\Expression\Regexp as RegexpExpression;
use Rak200\SqlBuilder\Common\Expression\Row as RowExpression;
use Rak200\SqlBuilder\Common\Expression\Sql as SqlExpression;
use Rak200\SqlBuilder\Common\Expression\StringAgg as StringAggExpression;
use Rak200\SqlBuilder\Common\Expression\Subquery as SubqueryExpression;
use Rak200\SqlBuilder\Common\Expression\Truth as TruthExpression;
use Rak200\SqlBuilder\Common\Expression\Unary as UnaryExpression;
use Rak200\SqlBuilder\Common\Expression\UuidInput as UuidInputExpression;
use Rak200\SqlBuilder\Common\Expression\UuidOutput as UuidOutputExpression;
use Rak200\SqlBuilder\Common\Expression\Value as ValueExpression;
use Rak200\SqlBuilder\Common\Expression\Window as WindowExpression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Join;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Common\Reference\Identifier as SimpleIdentifier;
use Rak200\SqlBuilder\Common\Reference\Table as TableReference;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Dsn\DsnParser;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dml\Cte;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;
use Rak200\SqlBuilder\Prepared\Binder;
use Stringable;

/**
 * Abstract base for SQL dialects.
 *
 * A dialect knows how to render every builder component to a SQL string. The
 * default dialect ({@see DefaultDialect}) permits every feature; database- and
 * version-specific dialects subclass it and override only the renderers that
 * need to deviate (e.g. PostgreSQL uses double-quoted identifiers and rejects
 * `ON DUPLICATE KEY UPDATE`).
 *
 * A dialect renders for one version of its engine, {@see $version}, and refuses
 * what that version lacks; {@see supports()} answers ahead of rendering. One
 * given no version renders for the oldest it takes, {@see self::MINIMUM_VERSION}.
 *
 * Dialects are stateless after construction and may be shared safely. The
 * default singleton is exposed via {@see Dialect::default()}; runtime
 * selection from a connection is provided by {@see Dialect::fromPdo()}, and
 * from a PDO-style DSN by {@see Dialect::fromDsn()}.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
abstract class Dialect
{
    /**
     * The oldest version of its engine the dialect renders for, as digits and dots, or null where it names
     * none. The dialect refuses an older one, and renders for this one where it is given no version.
     */
    public const ?string MINIMUM_VERSION = null;

    /**
     * Active parameter binder during a `prepare()` render, or null in
     * inline-rendering mode.
     *
     * Renderers consult this to decide whether to emit a placeholder via
     * the binder or to inline-quote the value through {@see quoteValue()}.
     * It is only non-null on a dialect instance returned by
     * {@see withBinder()} — the singleton from {@see default()} is never
     * mutated.
     */
    public private(set) ?Binder $binder = null;

    /**
     * The version of its engine this dialect renders for, as digits and dots (`12.3.4`), or null where
     * it was given none, and renders for {@see self::MINIMUM_VERSION}.
     */
    public private(set) ?string $version = null;

    /** The expression {@see renderProjection()} is rendering, or null outside one. */
    private ?ExpressionInterface $projection = null;

    private static ?Dialect $default = null;

    /**
     * Take the version of the engine the dialect renders for.
     *
     * @param ?string $version The engine's version, such as `12.3` or `18.7`. Its leading digits and
     *                         dots are kept and the rest is dropped, so a server's own report of its
     *                         version, `12.3.4-MariaDB-ubu2404`, is taken as it is. Null renders for
     *                         the oldest version, {@see self::MINIMUM_VERSION}.
     *
     * @throws InvalidArgumentException when the version does not start with a digit, or is before {@see self::MINIMUM_VERSION}
     */
    public function __construct(?string $version = null)
    {
        if ($version === null) {
            return;
        }

        if (preg_match('/^\d+(?:\.\d+)*/', $version, $match) !== 1) {
            throw new InvalidArgumentException("A dialect's version starts with its digits, such as 12.3; got '{$version}'.");
        }

        $this->version = $match[0];

        if (static::MINIMUM_VERSION !== null && !$this->versionAtLeast(static::MINIMUM_VERSION)) {
            throw new InvalidArgumentException(static::class . ' renders for version ' . static::MINIMUM_VERSION . " and later, and {$this->version} is before it.");
        }
    }

    /**
     * Whether this dialect renders a feature, for the version it renders for.
     *
     * A feature its engine gained in a later version than the dialect's, or than the oldest one where the
     * dialect has none, is not supported, and rendering it throws {@see UnsupportedFeatureException}.
     */
    public function supports(Feature $feature): bool
    {
        $since = $this->supportedSince($feature);

        return is_string($since) ? $this->versionAtLeast($since) : $since;
    }

    /**
     * The version of its engine from which this dialect renders a feature.
     *
     * Every feature, from every version, here: a dialect that refuses one overrides this, and the
     * renderers that gate on a version read it through {@see supports()}.
     *
     * @return bool|string true for every version, false for none, or the first version that has it
     */
    public function supportedSince(Feature $feature): bool|string
    {
        return true;
    }

    /**
     * Whether this dialect renders for the version given or a later one.
     *
     * One given no version renders for {@see self::MINIMUM_VERSION}, and where that is null too, for no
     * version at all. A number that either version leaves out counts as zero, so a dialect for `13` renders
     * for `13.0`.
     *
     * @param string $version A version as digits and dots, such as `13.0`.
     */
    public function versionAtLeast(string $version): bool
    {
        // version_compare() puts 13 below 13.0, so the version asked for loses the zeros it ends in.
        // No version compares below every version, as version_compare() puts the empty string first.
        return version_compare($this->version ?? static::MINIMUM_VERSION ?? '', preg_replace('/(?:\.0+)+$/', '', $version) ?? $version, '>=');
    }

    /**
     * Factory for the dialect's preferred binder.
     *
     * Every dialect here returns the default {@see Binder}, which emits `?` for
     * every value and records where each key landed. A dialect for another
     * engine may return a subclass, which still has to emit `?`, the one
     * placeholder every supported engine binds in either prepare mode, and
     * record each key's positions, which `PreparedStatement::bind()` reads.
     *
     * @return Binder a fresh binder, ready to accumulate values
     */
    public function newBinder(): Binder
    {
        return new Binder();
    }

    /**
     * Return a clone of this dialect with the given binder attached.
     *
     * Cloning isolates the binder state on a one-shot dialect instance so
     * the process-wide {@see default()} singleton (used by `__toString()`)
     * is never observed in bind mode. Renderer caches on the clone are
     * reset so newly-instantiated renderers point at the clone, not the
     * source dialect.
     *
     * @param null|Binder $binder binder to attach, or null to clear
     *
     * @return static a clone configured with the given binder
     */
    public function withBinder(?Binder $binder): static
    {
        $clone = clone $this;
        $clone->binder = $binder;

        return $clone;
    }

    /**
     * Render an expression where its alias is SQL: an item of a select list or of a RETURNING
     * list, or an expression rendered on its own.
     *
     * The expression's own alias renders, and an alias on anything nested in it does not. Inside
     * an operand — under `OVER`, in a comparison, as a function's argument, in GROUP BY or
     * ORDER BY — `AS` is a syntax error, and an aggregate carries a default alias wherever it goes.
     * A projection nested in it, such as a scalar subquery's select list, renders its own aliases
     * and hands the outer one back when it is done.
     *
     * @param ExpressionInterface $expression the projected expression
     *
     * @return string the SQL, with the expression's alias where it has one
     */
    public function renderProjection(ExpressionInterface $expression): string
    {
        $outer = $this->projection;
        $this->projection = $expression;

        try {
            return $this->renderExpression($expression);
        } finally {
            $this->projection = $outer;
        }
    }

    /**
     * Whether an expression is the one {@see renderProjection()} is rendering, the only place its
     * alias renders.
     *
     * @param ExpressionInterface $expression the expression a renderer is about to alias
     */
    public function isProjection(ExpressionInterface $expression): bool
    {
        return $this->projection === $expression;
    }

    /**
     * Quote a SQL identifier (column name, table name, etc), each part of a qualified name on its own.
     * An escaped dot is no end of a part, as {@see Name} says.
     *
     * @param string $identifier the identifier to quote
     *
     * @return string the quoted identifier
     */
    abstract public function quoteIdentifier(string $identifier): string;

    /**
     * Quote one identifier whole, such as an index's name: a dot in it is part of the name, where
     * {@see quoteIdentifier()} would start another part. An escape reads the same in both.
     *
     * @param string $identifier the identifier to quote, dots included
     *
     * @return string the quoted identifier
     */
    abstract public function quoteSingleIdentifier(string $identifier): string;

    /**
     * Quote a SQL value for safe inclusion in SQL queries.
     *
     * @param mixed $value the value to quote: null, a bool, an int, a float, a string, a Stringable, a
     *                     backed enum, whose value is quoted, or a date and time, quoted as
     *                     {@see dateTimeLiteral()} writes it
     *
     * @return string the quoted value
     *
     * @throws InvalidArgumentException if the value is none of those
     */
    abstract public function quoteValue(mixed $value): string;

    /**
     * The value a placeholder carries for a value, as PDO can bind it.
     *
     * Null, a bool, an int, a float and a string are themselves. A backed enum is its value, a date
     * and time the text {@see dateTimeLiteral()} writes, and a Stringable its string: the values
     * {@see quoteValue()} writes inline, before they are quoted.
     *
     * @param mixed $value the value a statement was given
     *
     * @return null|bool|float|int|string the value to bind
     *
     * @throws InvalidArgumentException for an array, which no placeholder can carry, and any other
     *                                  value PDO cannot bind, such as an object of another kind
     */
    public function parameterValue(mixed $value): bool|float|int|string|null
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof DateTimeInterface) {
            return $this->dateTimeLiteral($value);
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        throw new InvalidArgumentException(is_array($value)
            ? 'An array cannot be bound to one placeholder; Expr::in() renders a list with one placeholder per item.'
            : 'Cannot bind a value of type ' . get_debug_type($value) . '.');
    }

    /**
     * Refuse a value in `Expr::uuid()` that this dialect's engine would keep as something else.
     *
     * It is asked of a literal, and of the value of a placeholder each time one is bound to it, both
     * as {@see parameterValue()} gives them. Default: nothing is refused, as PostgreSQL refuses a text
     * that is not a UUID itself, and an engine that keeps the text gives it back as it was.
     *
     * @param null|bool|float|int|string $value the value, or null where there is none
     *
     * @throws InvalidArgumentException when the engine would keep something else
     */
    public function checkUuid(bool|float|int|string|null $value): void {}

    /**
     * The text a date and time is written as, inline and bound: `Y-m-d H:i:s`, then the microseconds
     * when there are any, in the value's own time zone.
     *
     * The column decides what it keeps: a `DATE` keeps the date, and a column without fractional
     * seconds drops them, which MariaDB truncates and PostgreSQL rounds.
     *
     * @param DateTimeInterface $value the date and time to write
     */
    public function dateTimeLiteral(DateTimeInterface $value): string
    {
        return $value->format($value->format('u') === '000000' ? 'Y-m-d H:i:s' : 'Y-m-d H:i:s.u');
    }

    /**
     * The type a column renders with, its size and its attributes included.
     *
     * Default: the `DataType` case's SQL name, followed by {@see columnSize()} and {@see
     * columnAttributes()}, or the name of its enumerated type in place of the first two for a column
     * that gives one. A dialect whose engine names types differently overrides it, as PostgreSQL
     * does; both the column definition and PostgreSQL's `ALTER COLUMN … TYPE` read it.
     *
     * @throws InvalidArgumentException where {@see columnSize()} refuses the size, or {@see columnAttributes()} an attribute, and for an enumerated type on a column that is no `Enum` or has a length
     */
    public function columnType(Column $column): string
    {
        $type = $column->enumType === null
            ? $column->type->value . $this->columnSize($column)
            : $this->enumTypeName($column, $column->enumType);

        return $type . $this->columnAttributes($column);
    }

    /**
     * Resolve a table name before it is quoted.
     *
     * Returns the input unchanged on the default dialect; vendor dialects
     * that lack first-class schema support (e.g.
     * {@see MariaDbDialect}) override this
     * to flatten `schema.table` into a single identifier such as
     * `schema_table`, preserving the multi-tenant intent of the caller.
     *
     * Renderers that emit a *table* identifier (CREATE/ALTER TABLE, FROM,
     * JOIN, REFERENCES, ON, CREATE VIEW, CREATE SEQUENCE, …) must run table
     * names through this hook before quoting. An override reads the name's parts with
     * {@see Name::parts()}, which leaves an escaped dot in its part.
     *
     * @param string $name table name, optionally schema-qualified
     *
     * @return string resolved name suitable for {@see quoteIdentifier()}
     */
    public function resolveTableName(string $name): string
    {
        return $name;
    }

    /**
     * Resolve a column reference whose name may include a schema qualifier.
     *
     * Default: identity. MariaDB-style dialects override this to flatten the
     * leading two parts of three-part identifiers (`schema.table.column` →
     * `schema_table.column`) so that schema-simulated tables remain
     * addressable inside expressions.
     *
     * @param string $name possibly qualified column reference
     *
     * @return string resolved identifier suitable for {@see quoteIdentifier()}
     */
    public function resolveColumnReference(string $name): string
    {
        return $name;
    }

    /**
     * The LIMIT an OFFSET given alone renders after, or null when an OFFSET can stand alone.
     *
     * SQLite and MariaDB parse OFFSET only after a LIMIT, and each takes a different unbounded one:
     * SQLite reads `-1` as no limit, and MariaDB rejects a negative limit but takes the largest
     * unsigned BIGINT. Default: `-1`, as SQLite takes it.
     *
     * @return null|string the limit as it renders, or null to render the OFFSET alone
     */
    public function unboundedLimit(): ?string
    {
        return '-1';
    }

    // --- DML ----------------------------------------------------------------

    /** Render a SELECT statement. */
    abstract public function renderSelect(Select $component): string;

    /** Render an INSERT statement. */
    abstract public function renderInsert(Insert $component): string;

    /** Render an UPDATE statement. */
    abstract public function renderUpdate(Update $component): string;

    /** Render a DELETE statement. */
    abstract public function renderDelete(Delete $component): string;

    /** Render a set operation: UNION, INTERSECT or EXCEPT. */
    abstract public function renderSet(Set $component): string;

    /** Render one entry of a WITH clause. */
    abstract public function renderCte(Cte $component): string;

    /** Render a MERGE statement. */
    abstract public function renderMerge(Merge $component): string;

    // --- DDL ----------------------------------------------------------------

    /** Render a CREATE, ALTER, DROP or TRUNCATE TABLE statement. */
    abstract public function renderTable(Table $component): string;

    /**
     * Render the statements a table takes, in the order they run: one, unless the engine takes an
     * index, or an ALTER TABLE operation, only in a statement of its own.
     *
     * @return list<string>
     */
    abstract public function renderTableStatements(Table $component): array;

    /** Render a column definition. */
    abstract public function renderColumn(Column $component): string;

    /** Render a CREATE or DROP VIEW statement. */
    abstract public function renderView(View $component): string;

    /** Render a CREATE, ALTER or DROP SEQUENCE statement. */
    abstract public function renderSequence(Sequence $component): string;

    /** Render a CREATE, ALTER or DROP TYPE statement. */
    abstract public function renderEnumType(EnumType $component): string;

    /** Render a CREATE or DROP INDEX statement. */
    abstract public function renderIndex(Index $component): string;

    /**
     * Render an index as part of its table's definition, `[UNIQUE] INDEX name (keys)`, the form
     * `CREATE TABLE` and `ALTER TABLE ... ADD` share.
     */
    abstract public function renderIndexDefinition(Index $component, Table $table): string;

    /** Render a CREATE, ALTER or DROP SCHEMA statement. */
    abstract public function renderSchema(Schema $component): string;

    /** Render a GRANT. */
    abstract public function renderGrant(Grant $component): string;

    /** Render a REVOKE. */
    abstract public function renderRevoke(Revoke $component): string;

    /**
     * Render the statements a REVOKE takes, in the order they run: the one {@see renderRevoke()} gives,
     * unless the engine takes it only as several.
     *
     * @return list<string>
     */
    public function renderRevokeStatements(Revoke $component): array
    {
        return [$this->renderRevoke($component)];
    }

    /** Render a PRIMARY KEY constraint. */
    abstract public function renderPrimaryKey(PrimaryKey $component): string;

    /** Render a UNIQUE constraint. */
    abstract public function renderUniqueKey(UniqueKey $component): string;

    /** Render a FOREIGN KEY constraint. */
    abstract public function renderForeignKey(ForeignKey $component): string;

    /** Render a CHECK constraint. */
    abstract public function renderCheck(Check $component): string;

    // --- Common -------------------------------------------------------------

    /** Render two operands joined by an operator. */
    abstract public function renderBinaryExpression(BinaryExpression $component): string;

    /** Render a prefix operator and its operand. */
    abstract public function renderUnaryExpression(UnaryExpression $component): string;

    /** Render a CASE expression. */
    abstract public function renderCaseExpression(CaseExpression $component): string;

    /** Render a projected column, with its alias. */
    abstract public function renderColumnExpression(ColumnExpression $component): string;

    /** Render a column reference. */
    abstract public function renderColumnReference(ColumnReference $component): string;

    /** Render a literal, quoted. */
    abstract public function renderValueExpression(ValueExpression $component): string;

    /** Render a placeholder, binding its value when a binder is attached. */
    abstract public function renderParameterExpression(ParameterExpression $component): string;

    /** Render a value bound for a UUID column. */
    abstract public function renderUuidInputExpression(UuidInputExpression $component): string;

    /** Render a UUID column read back as text. */
    abstract public function renderUuidOutputExpression(UuidOutputExpression $component): string;

    /** Render raw SQL, verbatim. */
    abstract public function renderRawExpression(RawExpression $component): string;

    /** Render raw SQL that takes values, each where its placeholder stands. */
    abstract public function renderSqlExpression(SqlExpression $component): string;

    /** Render a condition that holds for every row or for none. */
    abstract public function renderTruthExpression(TruthExpression $component): string;

    /** Render a row value, `(a, b)`. */
    abstract public function renderRowExpression(RowExpression $component): string;

    /** Render a function call. */
    abstract public function renderFunctionExpression(FunctionExpression $component): string;

    /** Render a ROLLUP, CUBE or GROUPING SETS expression. */
    abstract public function renderGroupingExpression(GroupingExpression $component): string;

    /** Render an EXISTS test. */
    abstract public function renderExistsExpression(ExistsExpression $component): string;

    /** Render the next value of a sequence. */
    abstract public function renderNextValueExpression(NextValueExpression $component): string;

    /** Render a column of the row an upsert tried to insert. */
    abstract public function renderExcludedExpression(ExcludedExpression $component): string;

    /** Render text joined end to end. */
    abstract public function renderConcatExpression(ConcatExpression $component): string;

    /** Render a value converted to a type. */
    abstract public function renderCastExpression(CastExpression $component): string;

    /** Render a random number. */
    abstract public function renderRandomExpression(RandomExpression $component): string;

    /** Render a part of a date or time. */
    abstract public function renderExtractExpression(ExtractExpression $component): string;

    /** Render a date moved by an amount of a unit. */
    abstract public function renderDateAddExpression(DateAddExpression $component): string;

    /** Render the values of a group joined into one text. */
    abstract public function renderStringAggExpression(StringAggExpression $component): string;

    /** Render the JSON at a path in a document. */
    abstract public function renderJsonExpression(JsonExpression $component): string;

    /** Render the value at a path in a JSON document, as text. */
    abstract public function renderJsonTextExpression(JsonTextExpression $component): string;

    /** Render whether a JSON document has a value at a path. */
    abstract public function renderJsonHasKeyExpression(JsonHasKeyExpression $component): string;

    /** Render whether a JSON document holds a scalar. */
    abstract public function renderJsonContainsExpression(JsonContainsExpression $component): string;

    /** Render the number of elements of a JSON array. */
    abstract public function renderJsonLengthExpression(JsonLengthExpression $component): string;

    /** Render a LIKE match that may ignore case and name an escape character. */
    abstract public function renderLikeExpression(LikeExpression $component): string;

    /** Render a regular-expression match that may ignore case. */
    abstract public function renderRegexpExpression(RegexpExpression $component): string;

    /** Render a subquery used as an expression. */
    abstract public function renderSubqueryExpression(SubqueryExpression $component): string;

    /** Render an unqualified identifier, the only kind a USING list takes. */
    abstract public function renderSimpleIdentifier(SimpleIdentifier $component): string;

    /** Render a table reference, or a subquery under its alias. */
    abstract public function renderTableReference(TableReference $component): string;

    /** Render an ORDER BY entry. */
    abstract public function renderOrder(Order $component): string;

    /** Render a JOIN clause. */
    abstract public function renderJoin(Join $component): string;

    /** Render a window specification. */
    abstract public function renderWindow(Window $component): string;

    /** Render a function evaluated over a window. */
    abstract public function renderWindowExpression(WindowExpression $component): string;

    /**
     * Polymorphic dispatch by concrete expression type.
     *
     * Used by renderers to render nested {@see ExpressionInterface} instances
     * without each one duplicating the type-to-renderer switch.
     *
     * @param ExpressionInterface $expression any builder component
     *
     * @return string SQL produced by the matching typed renderer
     */
    public function renderExpression(ExpressionInterface $expression): string
    {
        return match (true) {
            $expression instanceof ExistsExpression => $this->renderExistsExpression($expression),
            $expression instanceof NextValueExpression => $this->renderNextValueExpression($expression),
            $expression instanceof ExcludedExpression => $this->renderExcludedExpression($expression),
            $expression instanceof ConcatExpression => $this->renderConcatExpression($expression),
            $expression instanceof CastExpression => $this->renderCastExpression($expression),
            $expression instanceof RandomExpression => $this->renderRandomExpression($expression),
            $expression instanceof ExtractExpression => $this->renderExtractExpression($expression),
            $expression instanceof DateAddExpression => $this->renderDateAddExpression($expression),
            $expression instanceof StringAggExpression => $this->renderStringAggExpression($expression),
            $expression instanceof JsonExpression => $this->renderJsonExpression($expression),
            $expression instanceof JsonTextExpression => $this->renderJsonTextExpression($expression),
            $expression instanceof JsonHasKeyExpression => $this->renderJsonHasKeyExpression($expression),
            $expression instanceof JsonContainsExpression => $this->renderJsonContainsExpression($expression),
            $expression instanceof JsonLengthExpression => $this->renderJsonLengthExpression($expression),
            $expression instanceof WindowExpression => $this->renderWindowExpression($expression),
            $expression instanceof BinaryExpression => $this->renderBinaryExpression($expression),
            $expression instanceof LikeExpression => $this->renderLikeExpression($expression),
            $expression instanceof RegexpExpression => $this->renderRegexpExpression($expression),
            $expression instanceof UnaryExpression => $this->renderUnaryExpression($expression),
            $expression instanceof CaseExpression => $this->renderCaseExpression($expression),
            $expression instanceof ColumnExpression => $this->renderColumnExpression($expression),
            $expression instanceof ColumnReference => $this->renderColumnReference($expression),
            $expression instanceof ValueExpression => $this->renderValueExpression($expression),
            $expression instanceof ParameterExpression => $this->renderParameterExpression($expression),
            $expression instanceof UuidInputExpression => $this->renderUuidInputExpression($expression),
            $expression instanceof UuidOutputExpression => $this->renderUuidOutputExpression($expression),
            $expression instanceof RawExpression => $this->renderRawExpression($expression),
            $expression instanceof SqlExpression => $this->renderSqlExpression($expression),
            $expression instanceof TruthExpression => $this->renderTruthExpression($expression),
            $expression instanceof RowExpression => $this->renderRowExpression($expression),
            $expression instanceof FunctionExpression => $this->renderFunctionExpression($expression),
            $expression instanceof GroupingExpression => $this->renderGroupingExpression($expression),
            $expression instanceof SubqueryExpression => $this->renderSubqueryExpression($expression),
            $expression instanceof SimpleIdentifier => $this->renderSimpleIdentifier($expression),
            $expression instanceof TableReference => $this->renderTableReference($expression),
            $expression instanceof Select => $this->renderSelect($expression),
            $expression instanceof Set => $this->renderSet($expression),
            $expression instanceof Cte => $this->renderCte($expression),
            $expression instanceof Insert => $this->renderInsert($expression),
            $expression instanceof Update => $this->renderUpdate($expression),
            $expression instanceof Delete => $this->renderDelete($expression),
            $expression instanceof Merge => $this->renderMerge($expression),
            $expression instanceof Table => $this->renderTable($expression),
            $expression instanceof Column => $this->renderColumn($expression),
            $expression instanceof View => $this->renderView($expression),
            $expression instanceof Sequence => $this->renderSequence($expression),
            $expression instanceof EnumType => $this->renderEnumType($expression),
            $expression instanceof Index => $this->renderIndex($expression),
            $expression instanceof Schema => $this->renderSchema($expression),
            $expression instanceof Grant => $this->renderGrant($expression),
            $expression instanceof Revoke => $this->renderRevoke($expression),
            $expression instanceof PrimaryKey => $this->renderPrimaryKey($expression),
            $expression instanceof UniqueKey => $this->renderUniqueKey($expression),
            $expression instanceof ForeignKey => $this->renderForeignKey($expression),
            $expression instanceof Check => $this->renderCheck($expression),
            default => (string) $expression,
        };
    }

    /**
     * Default singleton, lazily instantiated.
     *
     * @return self the shared {@see DefaultDialect} instance
     */
    public static function default(): self
    {
        return self::$default ??= new DefaultDialect();
    }

    /**
     * Resolve a dialect from a PDO-style DSN.
     *
     * Unknown schemes fall back to {@see DefaultDialect}. A `version`
     * query-string parameter becomes the dialect's version, as in
     * `mariadb://h/db?version=13.0`.
     *
     * @param string $dsn the DSN string
     *
     * @return self the matching dialect
     *
     * @throws InvalidArgumentException for a version before the oldest one the dialect renders for
     */
    public static function fromDsn(string $dsn): self
    {
        return DsnParser::parse($dsn);
    }

    /**
     * Resolve the dialect for the server a connection is open to, with that server's version.
     *
     * The driver picks the engine and the server reports its version. PDO's `mysql` driver serves
     * MariaDB and MySQL alike, and MariaDB names itself in its version; a MySQL server gets the
     * MariaDB dialect with no version, as a MySQL version is no measure of MariaDB's features, so it
     * renders for the oldest MariaDB the dialect takes. Any other driver gets {@see DefaultDialect}.
     *
     * @return self the dialect for the server, at its version
     *
     * @throws InvalidArgumentException for a server before the oldest version its dialect renders for
     */
    public static function fromPdo(PDO $pdo): self
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        // MariaDB names itself after its version, past the `5.5.5-` an older server puts first for
        // MySQL's clients, and before the release an enterprise build adds (`11.8.5-2-MariaDB`). The
        // dialect keeps the version's digits and drops the rest.
        return match ($driver) {
            'mysql' => preg_match('/\d+(?:\.\d+)*(?:-\d+)?-MariaDB/', self::serverVersion($pdo), $match) === 1
                ? DsnParser::resolve('mariadb', $match[0])
                : new MariaDbDialect(),
            'pgsql', 'sqlite' => DsnParser::resolve($driver, self::serverVersion($pdo)),
            default => new DefaultDialect(),
        };
    }

    /**
     * What follows a column's type name: `(255)` for a length or a precision alone, `(15,2)` for a
     * precision and a scale, `('new', 'paid')` for the values of an `Enum` or a `Set`, and nothing for
     * none of them.
     *
     * A scale goes on a `Decimal` alone, after its precision. A `Decimal` precision of 0 is refused, as
     * MariaDB reads `DECIMAL(0)` as `DECIMAL(10)` and PostgreSQL rejects it.
     *
     * @throws InvalidArgumentException for a scale on another type or without a precision, a `Decimal` precision of 0, values on another type, or where {@see columnValues()} refuses them
     */
    protected function columnSize(Column $column): string
    {
        if ($column->type === DataType::Enum || $column->type === DataType::Set) {
            return $this->columnValues($column);
        }

        if ($column->values !== []) {
            throw new InvalidArgumentException("Values go on an ENUM or a SET column alone, and {$column->name} is {$column->type->value}.");
        }

        if ($column->type === DataType::Decimal && $column->length === 0) {
            throw new InvalidArgumentException("MariaDB reads DECIMAL(0) as DECIMAL(10), and PostgreSQL rejects it; give {$column->name} a precision of 1 or more.");
        }

        if ($column->scale === null) {
            return $column->length === null ? '' : '(' . $column->length . ')';
        }

        if ($column->type !== DataType::Decimal) {
            throw new InvalidArgumentException("A scale goes on a DECIMAL column alone, and {$column->name} is {$column->type->value}.");
        }

        if ($column->length === null) {
            throw new InvalidArgumentException("{$column->name} has a scale and no precision; set both with precision().");
        }

        return '(' . $column->length . ',' . $column->scale . ')';
    }

    /**
     * The values of an `Enum` or a `Set`, each quoted as any string is: `('new', 'paid')`.
     *
     * No engine takes an empty list, or a length beside one. MariaDB rejects a value given twice in
     * strict mode, and outside it keeps both.
     *
     * @throws InvalidArgumentException for no value, a value given twice, or a length
     */
    protected function columnValues(Column $column): string
    {
        if ($column->values === []) {
            throw new InvalidArgumentException("{$column->name} is {$column->type->value} and has no values; give it some with values().");
        }

        if ($column->values !== array_unique($column->values)) {
            throw new InvalidArgumentException("{$column->name} is given a value twice in values().");
        }

        if ($column->length !== null || $column->scale !== null) {
            throw new InvalidArgumentException("{$column->type->value} takes values and no length; drop the length of {$column->name}.");
        }

        return '(' . implode(', ', array_map($this->quoteValue(...), $column->values)) . ')';
    }

    /**
     * What follows a column's type and its size: ` UNSIGNED` on a number, and ` CHARACTER SET name` and
     * ` COLLATE name` on a text. The engines read each as part of the type.
     *
     * Each is refused on a type that has none. MariaDB takes some of them there without a word: it drops
     * a collation on a number or a date, and `UNSIGNED` on a `YEAR`, and by a collation it makes a
     * `BLOB` a `TEXT` and a `BINARY` a `CHAR`.
     *
     * @throws InvalidArgumentException for an attribute on a type that has none such
     */
    protected function columnAttributes(Column $column): string
    {
        $numbers = [DataType::TinyInt, DataType::SmallInt, DataType::MediumInt, DataType::Int, DataType::BigInt, DataType::Decimal, DataType::Float, DataType::Double];
        if ($column->unsigned && !in_array($column->type, $numbers, true)) {
            throw new InvalidArgumentException("UNSIGNED goes on a number alone, and {$column->name} is {$column->type->value}.");
        }

        if (($column->charset !== null || $column->collation !== null) && !$column->type->isText()) {
            throw new InvalidArgumentException("A character set and a collation go on a text column alone, and {$column->name} is {$column->type->value}.");
        }

        if ($column->unsigned) {
            return ' UNSIGNED';
        }

        return ($column->charset === null ? '' : ' CHARACTER SET ' . $this->quoteSingleIdentifier($column->charset))
            . ($column->collation === null ? '' : ' COLLATE ' . $this->quoteIdentifier($column->collation));
    }

    /**
     * The name of the enumerated type an `Enum` column is of, as the statements of the type write it.
     *
     * @throws InvalidArgumentException for a column of another `DataType`, or one with a length
     */
    private function enumTypeName(Column $column, string $name): string
    {
        if ($column->type !== DataType::Enum) {
            throw new InvalidArgumentException("An enumerated type goes on an ENUM column alone, and {$column->name} is {$column->type->value}.");
        }

        if ($column->length !== null || $column->scale !== null) {
            throw new InvalidArgumentException("An enumerated type takes no length; drop the length of {$column->name}.");
        }

        return $this->quoteIdentifier($this->resolveTableName($name));
    }

    /** The version a connection's server reports, or an empty string where it reports none. */
    private static function serverVersion(PDO $pdo): string
    {
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);

        return is_string($version) ? $version : '';
    }
}
