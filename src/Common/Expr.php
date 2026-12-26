<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Enum\CastType;
use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Enum\GroupingMode;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOp;
use Rak200\SqlBuilder\Common\Enum\Operator\Math;
use Rak200\SqlBuilder\Common\Enum\Operator\Unary as UnaryOp;
use Rak200\SqlBuilder\Common\Expression\Binary;
use Rak200\SqlBuilder\Common\Expression\CaseWhen;
use Rak200\SqlBuilder\Common\Expression\Cast;
use Rak200\SqlBuilder\Common\Expression\Column;
use Rak200\SqlBuilder\Common\Expression\Concat;
use Rak200\SqlBuilder\Common\Expression\DateAdd;
use Rak200\SqlBuilder\Common\Expression\Excluded;
use Rak200\SqlBuilder\Common\Expression\Exists;
use Rak200\SqlBuilder\Common\Expression\Extract;
use Rak200\SqlBuilder\Common\Expression\Func;
use Rak200\SqlBuilder\Common\Expression\Grouping;
use Rak200\SqlBuilder\Common\Expression\Json;
use Rak200\SqlBuilder\Common\Expression\JsonContains;
use Rak200\SqlBuilder\Common\Expression\JsonLength;
use Rak200\SqlBuilder\Common\Expression\Like;
use Rak200\SqlBuilder\Common\Expression\Param;
use Rak200\SqlBuilder\Common\Expression\Random;
use Rak200\SqlBuilder\Common\Expression\Raw;
use Rak200\SqlBuilder\Common\Expression\Regexp;
use Rak200\SqlBuilder\Common\Expression\Row;
use Rak200\SqlBuilder\Common\Expression\Sql;
use Rak200\SqlBuilder\Common\Expression\StringAgg;
use Rak200\SqlBuilder\Common\Expression\Subquery;
use Rak200\SqlBuilder\Common\Expression\Truth;
use Rak200\SqlBuilder\Common\Expression\Unary;
use Rak200\SqlBuilder\Common\Expression\UuidInput;
use Rak200\SqlBuilder\Common\Expression\UuidOutput;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Common\Expression\Window as WindowExpr;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnRef;
use Rak200\SqlBuilder\Common\Reference\Identifier;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * Abstract SQL expression base class.
 *
 * Provides common functionality for all SQL expressions including alias support
 * and factory methods for creating various expression types. Concrete subclasses
 * carry their own state; rendering is delegated to a {@see Dialect}.
 *
 * Renamed from `Expression` to `Expr` in 0.9.0 — see CLAUDE.md "API density"
 * section.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
abstract class Expr implements ExpressionInterface
{
    /**
     * The alias this expression renders with, if any; written only through {@see as()}.
     */
    public private(set) ?string $alias = null;

    /**
     * Set an alias for the expression.
     *
     * @param null|string $alias the alias name
     */
    public function as(?string $alias): static
    {
        $this->alias = $alias;

        return $this;
    }

    /**
     * Render this expression with a specific dialect.
     */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderProjection($this);
    }

    /**
     * Render this expression in bind mode for the given dialect.
     */
    public function prepare(Dialect $dialect): PreparedStatement
    {
        $binder = $dialect->newBinder()->marking();

        return $binder->prepared($dialect->withBinder($binder)->renderProjection($this), $dialect);
    }

    /** Quote a SQL identifier via the default dialect (backwards-compatible shim). */
    public static function quoteIdentifier(string $identifier): string
    {
        return Dialect::default()->quoteIdentifier($identifier);
    }

    /** Quote a SQL value via the default dialect (backwards-compatible shim). */
    public static function quoteValue(mixed $value): string
    {
        return Dialect::default()->quoteValue($value);
    }

    /**
     * Create a raw SQL expression, written into the statement as it is.
     *
     * @param literal-string $sql the SQL, which the analyser holds to text written in the code, so
     *                            that request data cannot reach it
     */
    public static function raw(string $sql): Raw
    {
        return new Raw($sql);
    }

    /**
     * Create raw SQL that takes values: each `?` in the template takes the next positional value
     * and each `{name}` the value given under that name, as in
     * `Expr::sql('ts_rank(doc, plainto_tsquery(?)) > ?', $query, 0.1)` or
     * `Expr::sql('{col} @> {val}::jsonb', col: Expr::ref('tags'), val: $json)`.
     *
     * A value binds under `prepare()` and is quoted inline, a string included; an expression is
     * used as it is, and a `Select` or a `Set` becomes a subquery. The template is SQL, written as it is, so it
     * must not hold request data, and {@see Sql} says where a placeholder is read: `??` is a
     * literal question mark, and quoted text or a comment is text.
     *
     * @param literal-string $template the SQL, which the analyser holds to text written in the code;
     *                                 request data goes in the values
     *
     * @throws InvalidArgumentException when a quote or a comment is never closed, quoted text holds
     *                                  a backslash, or the placeholders and the values do not match
     */
    public static function sql(string $template, mixed ...$values): Sql
    {
        return new Sql($template, array_map(self::operand(...), $values));
    }

    /**
     * Create a SELECT-projection column expression with optional alias.
     *
     * Renamed from `column()` to `col()` in 0.9.0.
     */
    public static function col(string $name, ?string $alias = null): Column
    {
        return new Column($name, $alias);
    }

    /** Create a column reference for use inside conditions, ORDER BY, and GROUP BY. */
    public static function ref(string $name): ColumnRef
    {
        return new ColumnRef($name);
    }

    /**
     * Create a simple unqualified identifier for use in USING clauses.
     *
     * @throws InvalidArgumentException if $name contains a dot
     */
    public static function identifier(string $name): Identifier
    {
        return new Identifier($name);
    }

    /**
     * Create a literal value expression.
     *
     * Renamed from `value()` to `val()` in 0.9.0.
     */
    public static function val(mixed $value): Value
    {
        return new Value($value);
    }

    /**
     * A column of the row an upsert tried to insert, for the update that resolves the conflict:
     * `EXCLUDED.column` on PostgreSQL, SQLite and the default dialect, `VALUES(column)` on MariaDB.
     *
     * @param string $column the column's name, quoted whole as one identifier
     */
    public static function excluded(string $column): Excluded
    {
        return new Excluded($column);
    }

    /**
     * Mark a value as destined for a UUID column.
     *
     * MariaDB's dialect refuses one that is not a UUID as it renders or binds it, since the server there
     * would keep NULL or another UUID without an error; PostgreSQL refuses it itself.
     */
    public static function uuid(ExpressionInterface|string $value): UuidInput
    {
        return new UuidInput(
            $value instanceof ExpressionInterface ? $value : new Value($value)
        );
    }

    /**
     * Mark a column as carrying UUID-typed data for projection in `SELECT`.
     */
    public static function uuidColumn(string $name, ?string $alias = null): UuidOutput
    {
        return new UuidOutput(new Column($name, $alias));
    }

    /**
     * Create a prepared-statement parameter placeholder.
     */
    public static function param(int|string $key, mixed $value = null): Param
    {
        return new Param($key, $value);
    }

    /**
     * Create a function call expression.
     *
     * @param literal-string $name the function's name, written as it is, which the analyser holds
     *                             to text written in the code
     */
    public static function func(string $name, mixed ...$arguments): Func
    {
        return new Func($name, ...$arguments);
    }

    /**
     * A row value, `(a, b)`, which compares with another row item by item, in order:
     * `Expr::gt(Expr::row('created_at', 'id'), Expr::row(Expr::val($createdAt), $id))` is
     * `((created_at, id) > (?, ?))`.
     *
     * Each item is read as a function's argument is: an expression as it is, a string as a column,
     * and anything else as a value, so a string value goes through {@see val()}.
     *
     * @throws InvalidArgumentException when no item is given
     */
    public static function row(mixed ...$items): Row
    {
        return new Row(...array_map(self::normalize(...), $items));
    }

    /** Create a subquery expression. */
    public static function subquery(Select|Set $query, ?string $alias = null): Subquery
    {
        return new Subquery($query, $alias);
    }

    /** Create a binary expression. */
    public static function binary(mixed $left, BinaryOp|Math $operator, mixed $right): Binary
    {
        return new Binary(self::normalize($left), $operator, self::normalize($right));
    }

    /**
     * Compare a column with a value: `column = value`.
     *
     * The value is always a value, bound under `prepare()` and quoted inline, a string included;
     * pass an expression, such as `Expr::ref()`, to compare with something else. A `Select` or a `Set` becomes a
     * subquery. A null value renders `column IS NULL`, the comparison that can match.
     *
     * @param ExpressionInterface|string $column a column name, or any expression
     */
    public static function eq(ExpressionInterface|string $column, mixed $value): Binary
    {
        return $value === null ? self::isNull($column) : self::compare($column, BinaryOp::Eq, $value);
    }

    /**
     * Compare a column with a value: `column <> value`, the value always a value, as {@see eq()} takes it.
     *
     * A null value renders `column IS NOT NULL`, the comparison that can match.
     */
    public static function ne(ExpressionInterface|string $column, mixed $value): Binary
    {
        return $value === null ? self::isNotNull($column) : self::compare($column, BinaryOp::Ne, $value);
    }

    /** Compare a column with a value: `column < value`, the value always a value, as {@see eq()} takes it. */
    public static function lt(ExpressionInterface|string $column, mixed $value): Binary
    {
        return self::compare($column, BinaryOp::Lt, $value);
    }

    /** Compare a column with a value: `column <= value`, the value always a value, as {@see eq()} takes it. */
    public static function le(ExpressionInterface|string $column, mixed $value): Binary
    {
        return self::compare($column, BinaryOp::Le, $value);
    }

    /** Compare a column with a value: `column > value`, the value always a value, as {@see eq()} takes it. */
    public static function gt(ExpressionInterface|string $column, mixed $value): Binary
    {
        return self::compare($column, BinaryOp::Gt, $value);
    }

    /** Compare a column with a value: `column >= value`, the value always a value, as {@see eq()} takes it. */
    public static function ge(ExpressionInterface|string $column, mixed $value): Binary
    {
        return self::compare($column, BinaryOp::Ge, $value);
    }

    /** Match a column against a pattern: `column LIKE pattern`, the pattern always a value. */
    public static function like(ExpressionInterface|string $column, mixed $pattern): Binary
    {
        return self::compare($column, BinaryOp::Like, $pattern);
    }

    /** Match a column against a pattern: `column NOT LIKE pattern`, the pattern always a value. */
    public static function notLike(ExpressionInterface|string $column, mixed $pattern): Binary
    {
        return self::compare($column, BinaryOp::NotLike, $pattern);
    }

    /**
     * Match a column against a pattern regardless of case, the pattern always a value:
     * `column ILIKE pattern` on PostgreSQL, `LOWER(column) LIKE LOWER(pattern)` elsewhere.
     *
     * The pattern's `%` and `_` are wildcards. To match text as it was typed, use
     * {@see contains()}, {@see startsWith()} or {@see endsWith()}.
     */
    public static function ilike(ExpressionInterface|string $column, mixed $pattern): Like
    {
        return new Like(self::normalize($column), self::operand($pattern), caseInsensitive: true);
    }

    /**
     * Match a column that contains a text, each of its characters matching itself:
     * `column LIKE '%text%' ESCAPE '!'`, with `%`, `_` and `!` escaped in the text, which binds as
     * one value under `prepare()`.
     *
     * @param bool $caseInsensitive whether the match ignores case, as {@see ilike()} does; without it,
     *                              the match is as case-sensitive as the engine's `LIKE`
     */
    public static function contains(ExpressionInterface|string $column, string $text, bool $caseInsensitive = false): Like
    {
        return self::search($column, '%' . self::literal($text) . '%', $caseInsensitive);
    }

    /**
     * Match a column that starts with a text, each of its characters matching itself:
     * `column LIKE 'text%' ESCAPE '!'`, as {@see contains()} builds it.
     *
     * @param bool $caseInsensitive whether the match ignores case, as {@see ilike()} does
     */
    public static function startsWith(ExpressionInterface|string $column, string $prefix, bool $caseInsensitive = false): Like
    {
        return self::search($column, self::literal($prefix) . '%', $caseInsensitive);
    }

    /**
     * Match a column that ends with a text, each of its characters matching itself:
     * `column LIKE '%text' ESCAPE '!'`, as {@see contains()} builds it.
     *
     * @param bool $caseInsensitive whether the match ignores case, as {@see ilike()} does
     */
    public static function endsWith(ExpressionInterface|string $column, string $suffix, bool $caseInsensitive = false): Like
    {
        return self::search($column, '%' . self::literal($suffix), $caseInsensitive);
    }

    /**
     * Match a column against a regular expression, the pattern always a value: `REGEXP` on MariaDB,
     * SQLite and the default dialect, `~` on PostgreSQL.
     *
     * The match is case-sensitive on MariaDB and PostgreSQL alike, whatever the column's collation,
     * and with `caseInsensitive` it ignores case on both. SQLite's follows the application's
     * `regexp()` function, and SQLite refuses `caseInsensitive`.
     *
     * @param bool $caseInsensitive whether the match ignores case
     */
    public static function regexp(ExpressionInterface|string $column, mixed $pattern, bool $caseInsensitive = false): Regexp
    {
        return new Regexp(self::normalize($column), self::operand($pattern), $caseInsensitive);
    }

    /**
     * Test a column for membership: `column IN (…)`.
     *
     * A PHP array is a list of values, one placeholder per item under `prepare()`, strings included;
     * an empty one renders `(1 = 0)`, which matches no row. A `Select` or a `Set` becomes a subquery, and any
     * other expression is used as it is.
     *
     * @param array<mixed>|ExpressionInterface $values
     */
    public static function in(ExpressionInterface|string $column, array|ExpressionInterface $values): Binary
    {
        return self::compare($column, BinaryOp::In, $values);
    }

    /**
     * Test a column for non-membership: `column NOT IN (…)`, the list taken as {@see in()} takes it.
     *
     * An empty list renders `(1 = 1)`, which matches every row.
     *
     * @param array<mixed>|ExpressionInterface $values
     */
    public static function notIn(ExpressionInterface|string $column, array|ExpressionInterface $values): Binary
    {
        return self::compare($column, BinaryOp::NotIn, $values);
    }

    /** Test a column against a range: `column BETWEEN low AND high`, both bounds always values. */
    public static function between(ExpressionInterface|string $column, mixed $low, mixed $high): Binary
    {
        return self::range($column, BinaryOp::Between, $low, $high);
    }

    /** Test a column against a range: `column NOT BETWEEN low AND high`, both bounds always values. */
    public static function notBetween(ExpressionInterface|string $column, mixed $low, mixed $high): Binary
    {
        return self::range($column, BinaryOp::NotBetween, $low, $high);
    }

    /** Test a column for NULL: `column IS NULL`, the keyword written even under `prepare()`. */
    public static function isNull(ExpressionInterface|string $column): Binary
    {
        return new Binary(self::normalize($column), BinaryOp::Is, new Value(null));
    }

    /** Test a column for a value: `column IS NOT NULL`, the keyword written even under `prepare()`. */
    public static function isNotNull(ExpressionInterface|string $column): Binary
    {
        return new Binary(self::normalize($column), BinaryOp::IsNot, new Value(null));
    }

    /**
     * Compare two columns: `left = right`, both read as columns.
     *
     * The comparison a join condition makes, spelled so that neither side can be taken for a value.
     */
    public static function eqColumn(ExpressionInterface|string $left, ExpressionInterface|string $right): Binary
    {
        return new Binary(self::normalize($left), BinaryOp::Eq, self::normalize($right));
    }

    /** Create a unary expression. */
    public static function unary(UnaryOp $operator, mixed $operand): Unary
    {
        return new Unary($operator, self::normalize($operand));
    }

    /**
     * Match each column of a map with its value, every value always a value, the predicates joined
     * with `AND`: `['status' => 'open', 'role' => ['admin', 'editor']]` renders
     * `(status = ?) AND (role IN (?, ?))` under `prepare()`.
     *
     * A list becomes `IN`, an empty one matching no row, and `null` becomes `IS NULL`, as {@see in()}
     * and {@see eq()} take them; an expression is used as it is. The keys are column names, quoted
     * as identifiers, so a request may choose the values but not the keys: take the keys from the
     * columns the application allows a filter on.
     *
     * @param array<string, mixed> $criteria each column's name, and the value it must equal
     *
     * @throws InvalidArgumentException when the map is empty, which has no predicate to render, or a
     *                                  key is not a column's name
     */
    public static function equals(array $criteria): ExpressionInterface
    {
        if ($criteria === []) {
            throw new InvalidArgumentException('equals() takes at least one column.');
        }

        $terms = [];

        foreach ($criteria as $column => $value) {
            if (!is_string($column)) {
                throw new InvalidArgumentException("equals() takes a map of column to value, and key {$column} is not a column's name.");
            }

            $terms[] = is_array($value) ? self::in($column, $value) : self::eq($column, $value);
        }

        return self::and(...$terms);
    }

    /**
     * Pick what a request's choice stands for, from the choices allowed: the key a request sends, and
     * the column or expression it stands for, as in
     * `->orderBy(Expr::pick($request['sort'] ?? null, ['name' => 'u.name', 'joined' => 'u.created_at'], 'u.id'))`.
     *
     * The input only selects, and is never written into the statement. An input that is none of the
     * keys, or no string or integer at all, gives the default, and is refused where there is none.
     *
     * @template T of ExpressionInterface|string
     *
     * @param array<array-key, T> $allowed each choice a request may send, and what it stands for
     * @param null|T              $default what any other input stands for
     *
     * @return T
     *
     * @throws InvalidArgumentException when the input is none of the keys and there is no default
     */
    public static function pick(mixed $input, array $allowed, ExpressionInterface|string|null $default = null): ExpressionInterface|string
    {
        if ((is_string($input) || is_int($input)) && array_key_exists($input, $allowed)) {
            return $allowed[$input];
        }

        return $default ?? throw new InvalidArgumentException('The input is none of the choices allowed: ' . implode(', ', array_keys($allowed)) . '.');
    }

    /**
     * Join conditions with AND, left-associatively.
     *
     * With no terms it is the condition that holds for every row, `(1 = 1)`, so that a list of
     * filters may start empty. That condition changes nothing in an AND, so it drops out of one,
     * and settles an OR, which it stands for whole; an empty {@see or()} does the reverse.
     */
    public static function and(ExpressionInterface ...$terms): ExpressionInterface
    {
        return self::logical(BinaryOp::And, $terms);
    }

    /**
     * Join conditions with OR, left-associatively.
     *
     * With no terms it is the condition that holds for no row, `(1 = 0)`. That condition changes
     * nothing in an OR, so it drops out of one, and settles an AND, which it stands for whole; an
     * empty {@see and()} does the reverse.
     */
    public static function or(ExpressionInterface ...$terms): ExpressionInterface
    {
        return self::logical(BinaryOp::Or, $terms);
    }

    /** Create an EXISTS expression for subqueries. */
    public static function exists(Select|Set $query): Exists
    {
        return new Exists(new Subquery($query));
    }

    /** Create a NOT expression. */
    public static function not(mixed $expression): Unary
    {
        return new Unary(UnaryOp::Not, self::normalize($expression));
    }

    /** `SUM(expr) AS alias` — aliased to `SUM` by default. */
    public static function sum(mixed $expression, ?string $alias = null): Func
    {
        return self::func('SUM', $expression)->as($alias ?? 'SUM');
    }

    /** `AVG(expr) AS alias` — aliased to `AVG` by default. */
    public static function avg(mixed $expression, ?string $alias = null): Func
    {
        return self::func('AVG', $expression)->as($alias ?? 'AVG');
    }

    /** `COUNT(expr) AS alias` — `COUNT(*)` by default; aliased to `COUNT`. */
    public static function count(mixed $expression = '*', ?string $alias = null): Func
    {
        return self::func('COUNT', $expression)->as($alias ?? 'COUNT');
    }

    /** `MAX(expr) AS alias` — aliased to `MAX` by default. */
    public static function max(mixed $expression, ?string $alias = null): Func
    {
        return self::func('MAX', $expression)->as($alias ?? 'MAX');
    }

    /** `MIN(expr) AS alias` — aliased to `MIN` by default. */
    public static function min(mixed $expression, ?string $alias = null): Func
    {
        return self::func('MIN', $expression)->as($alias ?? 'MIN');
    }

    /**
     * The values of a group joined into one text, with a separator between each two:
     * `STRING_AGG(expr, separator)`, which MariaDB and SQLite write `GROUP_CONCAT()`. Aliased to
     * `STRING_AGG` by default, as the aggregates above are to their name, so the column has one name
     * on every engine; {@see StringAgg::orderBy()} orders the values.
     */
    public static function stringAgg(mixed $expression, string $separator, ?string $alias = null): StringAgg
    {
        return new StringAgg($expression, $separator)->as($alias ?? 'STRING_AGG');
    }

    /**
     * Text joined end to end, `(a || b)`, NULL when any part is NULL; MariaDB's dialect writes
     * `CONCAT()`. A string is a column, as in {@see func()}.
     *
     * @throws InvalidArgumentException when no part is given
     */
    public static function concat(mixed ...$parts): Concat
    {
        return new Concat(...$parts);
    }

    /** A value converted to a type, `CAST(expr AS type)`, with the type named as each engine names it. */
    public static function cast(mixed $expression, CastType $type): Cast
    {
        return new Cast($expression, $type);
    }

    /** A random number from 0, inclusive, to 1, exclusive: `RANDOM()`, MariaDB's `RAND()`. */
    public static function random(): Random
    {
        return new Random();
    }

    /** A part of a date or time, as a whole number: `EXTRACT(part FROM expr)`, SQLite's `STRFTIME()`. */
    public static function extract(DatePart $part, mixed $expression): Extract
    {
        return new Extract($part, $expression);
    }

    /**
     * A date, or a date and time, moved by an amount of a unit, back for a negative amount. A move by
     * months or years that lands past the end of a month lands on its last day, on every dialect.
     */
    public static function dateAdd(mixed $expression, ExpressionInterface|int $amount, DatePart $unit): DateAdd
    {
        return new DateAdd($expression, $amount, $unit);
    }

    /**
     * A JSON document, a column named by a string or an expression that gives JSON text, read at a
     * path with {@see Json::path()}, as text with {@see Json::text()}, and tested for a key with
     * {@see Json::hasKey()}. A {@see Json} is returned as it is.
     */
    public static function json(mixed $document): Json
    {
        return $document instanceof Json ? $document : new Json($document);
    }

    /**
     * Whether a JSON document is a scalar, or an array that holds it as one of its own elements: `@>`,
     * MariaDB's `JSON_CONTAINS()`, and a search with `json_each()` on SQLite. The document is a column
     * named by a string, an expression, or a {@see Json} read at a path.
     *
     * @throws InvalidArgumentException for a float that is not finite, or a string that is not valid
     *                                  UTF-8
     */
    public static function jsonContains(mixed $document, bool|float|int|string|null $value): JsonContains
    {
        return new JsonContains(self::json($document), $value);
    }

    /**
     * The number of elements of a JSON array, and NULL for any other value. The document is a column
     * named by a string, an expression, or a {@see Json} read at a path.
     */
    public static function jsonLength(mixed $document): JsonLength
    {
        return new JsonLength(self::json($document));
    }

    /**
     * Create a `CASE` expression.
     *
     * Pass a `$subject` for the simple form (`CASE subj WHEN val THEN ...`);
     * omit it for the searched form (`CASE WHEN cond THEN ...`).
     */
    public static function case(mixed $subject = null): CaseWhen
    {
        return new CaseWhen($subject === null ? null : self::normalize($subject));
    }

    /** Wrap a function call in an `OVER (...)` window clause. */
    public static function over(ExpressionInterface $function, Window $window): WindowExpr
    {
        return new WindowExpr($function, $window);
    }

    /** Create an arithmetic addition expression (e.g., `(a + b + c)`). */
    public static function add(mixed ...$operands): ExpressionInterface
    {
        return self::combine(Math::Add, ...$operands);
    }

    /** Create an arithmetic subtraction expression (e.g., `((a - b) - c)`). */
    public static function sub(mixed ...$operands): ExpressionInterface
    {
        return self::combine(Math::Sub, ...$operands);
    }

    /** Create an arithmetic multiplication expression (e.g., `(a * b * c)`). */
    public static function mul(mixed ...$operands): ExpressionInterface
    {
        return self::combine(Math::Mul, ...$operands);
    }

    /** Create an arithmetic division expression (e.g., `((a / b) / c)`). */
    public static function div(mixed ...$operands): ExpressionInterface
    {
        return self::combine(Math::Div, ...$operands);
    }

    /** Create an arithmetic modulo expression (e.g., `((a % b) % c)`). */
    public static function mod(mixed ...$operands): ExpressionInterface
    {
        return self::combine(Math::Mod, ...$operands);
    }

    /**
     * Create a `GROUPING SETS ((...), (...))` expression for `GROUP BY`.
     *
     * Each item may be a string column name, an `ExpressionInterface`, or an
     * array (rendered as a tuple, including `[]` for the grand-total grouping).
     *
     * @param array<ExpressionInterface|string>|ExpressionInterface|string ...$sets
     */
    public static function groupingSets(mixed ...$sets): Grouping
    {
        return new Grouping(GroupingMode::Sets, ...$sets);
    }

    /**
     * Create a `ROLLUP (a, b, c)` expression for `GROUP BY`.
     *
     * @param array<ExpressionInterface|string>|ExpressionInterface|string ...$expressions
     */
    public static function rollup(mixed ...$expressions): Grouping
    {
        return new Grouping(GroupingMode::Rollup, ...$expressions);
    }

    /**
     * Create a `CUBE (a, b, c)` expression for `GROUP BY`.
     *
     * @param array<ExpressionInterface|string>|ExpressionInterface|string ...$expressions
     */
    public static function cube(mixed ...$expressions): Grouping
    {
        return new Grouping(GroupingMode::Cube, ...$expressions);
    }

    /**
     * Normalize a value to an expression for use inside binary/unary operators.
     *
     * Strings become {@see ColumnRef} (no alias); other scalars become {@see Value}.
     */
    protected static function normalize(mixed $value): ExpressionInterface
    {
        if ($value instanceof ExpressionInterface) {
            return $value;
        }

        if (is_string($value)) {
            return new ColumnRef($value);
        }

        return new Value($value);
    }

    /**
     * Combine multiple operands with a binary operator, left-associatively.
     *
     * @throws InvalidArgumentException if no operands are provided
     */
    protected static function combine(BinaryOp|Math $operator, mixed ...$operands): ExpressionInterface
    {
        if (count($operands) === 0) {
            throw new InvalidArgumentException('At least one expression is required.');
        }

        $expression = self::normalize(array_shift($operands));

        foreach ($operands as $operand) {
            $expression = new Binary($expression, $operator, self::normalize($operand));
        }

        return $expression;
    }

    /**
     * Join conditions with AND or OR, where a condition that holds for every row or for none
     * either changes nothing or settles the whole.
     *
     * Both hold under SQL's three-valued logic: `x AND TRUE` and `x OR FALSE` are `x` whatever `x`
     * is, `NULL` included, and `x OR TRUE` is `TRUE` and `x AND FALSE` is `FALSE` likewise.
     *
     * @param array<ExpressionInterface> $terms
     */
    private static function logical(BinaryOp $operator, array $terms): ExpressionInterface
    {
        // What an AND of no terms is, and so what drops out of one: TRUE. For an OR, FALSE.
        $identity = $operator === BinaryOp::And;
        $kept = [];

        foreach ($terms as $term) {
            if (!$term instanceof Truth) {
                $kept[] = $term;
            } elseif ($term->holds !== $identity) {
                return $term;
            }
        }

        return $kept === [] ? new Truth($identity) : self::combine($operator, ...$kept);
    }

    /**
     * Normalize the value side of a value predicate: an expression stays as it is, a `Select` or a `Set`
     * becomes a subquery, and anything else becomes a value, a string included.
     */
    private static function operand(mixed $value): ExpressionInterface
    {
        if ($value instanceof Select || $value instanceof Set) {
            return new Subquery($value);
        }

        return $value instanceof ExpressionInterface ? $value : new Value($value);
    }

    /** A value predicate: a column, an operator and a value. */
    private static function compare(ExpressionInterface|string $column, BinaryOp $operator, mixed $value): Binary
    {
        return new Binary(self::normalize($column), $operator, self::operand($value));
    }

    /** A LIKE of a column against a pattern built from text, escaped as {@see literal()} escapes it. */
    private static function search(ExpressionInterface|string $column, string $pattern, bool $caseInsensitive): Like
    {
        return new Like(self::normalize($column), new Value($pattern), $caseInsensitive, '!');
    }

    /** Text as a LIKE pattern that matches it and nothing else, with `!` as the escape character. */
    private static function literal(string $text): string
    {
        return strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    /** A range predicate: a column, `BETWEEN` or `NOT BETWEEN`, and the two bounds joined by `AND`. */
    private static function range(ExpressionInterface|string $column, BinaryOp $operator, mixed $low, mixed $high): Binary
    {
        return new Binary(self::normalize($column), $operator, new Binary(self::operand($low), BinaryOp::And, self::operand($high)));
    }

    /** Render this expression in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderProjection($this);
    }
}
