<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dml;

use InvalidArgumentException;
use LogicException;
use Rak200\Collections\Vector;
use Rak200\SqlBuilder\Common\Composable;
use Rak200\SqlBuilder\Common\Enum\JoinType;
use Rak200\SqlBuilder\Common\Enum\Lock\Strength as LockStrength;
use Rak200\SqlBuilder\Common\Enum\Lock\WaitPolicy;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction as SortDirection;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls as NullsPlacement;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Row;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Join;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnRef;
use Rak200\SqlBuilder\Common\Reference\Table as TableReference;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

// Cte lives in this namespace; explicit use omitted to avoid self-import.

/**
 * SQL SELECT statement builder.
 *
 * Builds SELECT queries using a fluent interface. Rendering is delegated to
 * a {@see Dialect}; the builder is a thin data carrier — state, validation
 * and factory methods only.
 *
 * @author Ricardo Augusto Küstner <rak.ricardo@windowslive.com>
 */
final class Select implements PreparableStatement
{
    use Composable;
    use Pageable;
    use SingleStatement;

    /**
     * Why {@see seekAfter()} and {@see distinctOn()} refuse each other: the cursor filters the rows
     * before DISTINCT ON keeps one of each group, so the group a page ended on comes back on the next
     * page with another of its rows.
     */
    private const string SEEKING_DISTINCT_ON = 'seekAfter() puts its cursor in the WHERE, which filters the rows before DISTINCT ON keeps one of each group, so a group from the page before would come back with another of its rows: read the DISTINCT ON query as a derived table, and seek in the outer query.';

    /**
     * Common Table Expressions declared via with()/withRecursive().
     *
     * @var Vector<Cte>
     */
    public readonly Vector $ctes;

    /**
     * Whether any CTE was added via withRecursive(); promotes the WITH clause to WITH RECURSIVE.
     */
    public private(set) bool $recursive = false;

    /**
     * Whether to apply the DISTINCT modifier.
     */
    public private(set) bool $distinct = false;

    /**
     * The expressions of `DISTINCT ON`, whose groups each keep one row.
     *
     * @var Vector<ExpressionInterface>
     */
    public readonly Vector $distinctOn;

    /**
     * Selected columns or expressions.
     *
     * @var Vector<ExpressionInterface>
     */
    public readonly Vector $columns;

    /**
     * The FROM table or subquery.
     */
    public private(set) ?TableReference $from = null;

    /**
     * Registered JOIN clauses.
     *
     * @var Vector<Join>
     */
    public readonly Vector $joins;

    /**
     * The WHERE condition.
     */
    public private(set) ?ExpressionInterface $where = null;

    /**
     * GROUP BY expressions.
     *
     * @var Vector<ExpressionInterface>
     */
    public readonly Vector $groupBy;

    /**
     * The HAVING condition.
     */
    public private(set) ?ExpressionInterface $having = null;

    /**
     * ORDER BY entries.
     *
     * @var Vector<Order>
     */
    public readonly Vector $orderBy;

    /**
     * Row limit.
     */
    public private(set) ?int $limit = null;

    /**
     * Row offset.
     */
    public private(set) ?int $offset = null;

    /** The locking clause, from {@see forUpdate()} or {@see forShare()}; null while the rows are not locked. */
    public private(set) ?Lock $lock = null;

    /** Whether {@see seekAfter()} put its cursor in the `WHERE`, which {@see distinctOn()} then refuses. */
    private bool $seeking = false;

    /** Start an empty SELECT; {@see create()} is the fluent way in. */
    public function __construct()
    {
        $this->ctes = Vector::of(Cte::class);
        $this->columns = Vector::of(ExpressionInterface::class);
        $this->distinctOn = Vector::of(ExpressionInterface::class);
        $this->joins = Vector::of(Join::class);
        $this->groupBy = Vector::of(ExpressionInterface::class);
        $this->orderBy = Vector::of(Order::class);
    }

    /** Create a new empty SELECT builder. */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Append a Common Table Expression (`WITH name [(cols)] AS (query)`).
     *
     * Call multiple times to declare several CTEs in a single `WITH` clause.
     * For recursive references use {@see withRecursive()} (the clause is
     * promoted to `WITH RECURSIVE` even if only one of the CTEs is recursive).
     *
     * @param string                  $name    CTE name (referenceable like a table inside the body)
     * @param Select|Set              $query   CTE body
     * @param null|array<int, string> $columns optional explicit column-name list
     */
    public function with(string $name, Select|Set $query, ?array $columns = null): static
    {
        $this->ctes[] = new Cte($name, $query, $columns);

        return $this;
    }

    /**
     * Append a recursive CTE — promotes the surrounding `WITH` clause to
     * `WITH RECURSIVE` and registers the entry.
     *
     * @param string                  $name    CTE name
     * @param Select|Set              $query   CTE body (typically a {@see Set} with a UNION
     *                                         combining the base case and recursive step)
     * @param null|array<int, string> $columns optional explicit column-name list
     */
    public function withRecursive(string $name, Select|Set $query, ?array $columns = null): static
    {
        $this->recursive = true;
        $this->ctes[] = new Cte($name, $query, $columns);

        return $this;
    }

    /** Add the `DISTINCT` modifier to the SELECT clause. */
    public function distinct(): static
    {
        $this->distinct = true;

        return $this;
    }

    /**
     * Keep the first row of each group of rows that are equal on the given expressions:
     * `DISTINCT ON (...)`, which only PostgreSQL has.
     *
     * The first row is the first in the `ORDER BY`, which PostgreSQL requires to start with the same
     * expressions; end it with a column that breaks ties, or a group keeps any of the rows that sort
     * first. Each call appends, and a string is a column. Beside {@see distinct()}, it renders alone:
     * the rows it keeps are already distinct, and PostgreSQL rejects the two together.
     *
     * @throws LogicException when the query already seeks with {@see seekAfter()}
     */
    public function distinctOn(ExpressionInterface|string ...$expressions): static
    {
        if ($this->seeking) {
            throw new LogicException(self::SEEKING_DISTINCT_ON);
        }

        foreach ($expressions as $expression) {
            $this->distinctOn[] = $expression instanceof ExpressionInterface ? $expression : Expression::ref($expression);
        }

        return $this;
    }

    /**
     * Append projections to the SELECT clause.
     *
     * Strings become {@see Expression::col()} expressions; pre-built
     * `ExpressionInterface` instances (column expressions with aliases,
     * aggregates, raw SQL, …) pass through unchanged.
     *
     * @param ExpressionInterface|string ...$expressions
     */
    public function select(mixed ...$expressions): static
    {
        foreach ($expressions as $expression) {
            $this->columns[] = $expression instanceof ExpressionInterface
                ? $expression
                : Expression::col((string) $expression);
        }

        return $this;
    }

    /**
     * Set the FROM source — either a table name or a subquery, which is a SELECT or a set operation.
     *
     * Subqueries must carry an alias (`from($sub, 'alias')`).
     */
    public function from(Select|Set|string $table, ?string $alias = null): static
    {
        $this->from = new TableReference($table, $alias);

        return $this;
    }

    /** Append an `INNER JOIN`. */
    public function join(Select|Set|string $table, ?string $alias = null, ?ExpressionInterface $on = null): static
    {
        $this->joins[] = new Join(JoinType::INNER, $table, $alias, $on);

        return $this;
    }

    /** Append a `LEFT JOIN`. */
    public function leftJoin(Select|Set|string $table, ?string $alias = null, ?ExpressionInterface $on = null): static
    {
        $this->joins[] = new Join(JoinType::LEFT, $table, $alias, $on);

        return $this;
    }

    /** Append a `RIGHT JOIN`. */
    public function rightJoin(Select|Set|string $table, ?string $alias = null, ?ExpressionInterface $on = null): static
    {
        $this->joins[] = new Join(JoinType::RIGHT, $table, $alias, $on);

        return $this;
    }

    /** Append a `FULL JOIN`. */
    public function fullJoin(Select|Set|string $table, ?string $alias = null, ?ExpressionInterface $on = null): static
    {
        $this->joins[] = new Join(JoinType::FULL, $table, $alias, $on);

        return $this;
    }

    /** Append a `CROSS JOIN` (Cartesian product; no `ON` allowed). */
    public function crossJoin(Select|Set|string $table, ?string $alias = null): static
    {
        $this->joins[] = new Join(JoinType::CROSS, $table, $alias);

        return $this;
    }

    /** Append a `NATURAL INNER JOIN` (auto-pairs columns of the same name). */
    public function naturalJoin(Select|Set|string $table, ?string $alias = null): static
    {
        $this->joins[] = new Join(JoinType::INNER, $table, $alias)->natural();

        return $this;
    }

    /** Append a `NATURAL LEFT JOIN`. */
    public function naturalLeftJoin(Select|Set|string $table, ?string $alias = null): static
    {
        $this->joins[] = new Join(JoinType::LEFT, $table, $alias)->natural();

        return $this;
    }

    /** Append a `NATURAL RIGHT JOIN`. */
    public function naturalRightJoin(Select|Set|string $table, ?string $alias = null): static
    {
        $this->joins[] = new Join(JoinType::RIGHT, $table, $alias)->natural();

        return $this;
    }

    /** Append a `NATURAL FULL JOIN`. */
    public function naturalFullJoin(Select|Set|string $table, ?string $alias = null): static
    {
        $this->joins[] = new Join(JoinType::FULL, $table, $alias)->natural();

        return $this;
    }

    /**
     * Append an `INNER JOIN ... USING (cols)`.
     *
     * @param array<ExpressionInterface|string> $columns strings become identifiers
     */
    public function joinUsing(Select|Set|string $table, array $columns, ?string $alias = null): static
    {
        $this->joins[] = new Join(JoinType::INNER, $table, $alias)->using(...$columns);

        return $this;
    }

    /**
     * Append a `LEFT JOIN ... USING (cols)`.
     *
     * @param array<ExpressionInterface|string> $columns strings become identifiers
     */
    public function leftJoinUsing(Select|Set|string $table, array $columns, ?string $alias = null): static
    {
        $this->joins[] = new Join(JoinType::LEFT, $table, $alias)->using(...$columns);

        return $this;
    }

    /**
     * Append a `RIGHT JOIN ... USING (cols)`.
     *
     * @param array<ExpressionInterface|string> $columns strings become identifiers
     */
    public function rightJoinUsing(Select|Set|string $table, array $columns, ?string $alias = null): static
    {
        $this->joins[] = new Join(JoinType::RIGHT, $table, $alias)->using(...$columns);

        return $this;
    }

    /**
     * Append a `FULL JOIN ... USING (cols)`.
     *
     * @param array<ExpressionInterface|string> $columns strings become identifiers
     */
    public function fullJoinUsing(Select|Set|string $table, array $columns, ?string $alias = null): static
    {
        $this->joins[] = new Join(JoinType::FULL, $table, $alias)->using(...$columns);

        return $this;
    }

    /**
     * INNER JOIN LATERAL — the joined relation may reference columns from
     * earlier FROM items. Typically used with subquery joins.
     */
    public function lateralJoin(Select|Set|string $table, ?string $alias = null, ?ExpressionInterface $on = null): static
    {
        $this->joins[] = new Join(JoinType::INNER, $table, $alias, $on)->lateral();

        return $this;
    }

    /** LEFT JOIN LATERAL — see {@see lateralJoin()}. */
    public function leftLateralJoin(Select|Set|string $table, ?string $alias = null, ?ExpressionInterface $on = null): static
    {
        $this->joins[] = new Join(JoinType::LEFT, $table, $alias, $on)->lateral();

        return $this;
    }

    /**
     * CROSS JOIN LATERAL — common with set-returning functions where no `ON`
     * predicate is needed.
     */
    public function crossLateralJoin(Select|Set|string $table, ?string $alias = null): static
    {
        $this->joins[] = new Join(JoinType::CROSS, $table, $alias)->lateral();

        return $this;
    }

    /**
     * Add a `WHERE` predicate. Successive calls AND-compose with the existing
     * condition; use {@see orWhere()} to OR-compose instead.
     */
    public function where(ExpressionInterface $condition): static
    {
        $this->where = $this->where === null ? $condition : Expression::and($this->where, $condition);

        return $this;
    }

    /**
     * Add a `WHERE` predicate that matches each column of a map with its value, AND-composing with
     * the existing condition, as {@see Expression::equals()} builds it: every value binds under
     * `prepare()`, a list becomes `IN` and `null` becomes `IS NULL`. An empty map, as a request with no
     * filter gives, adds no condition.
     *
     * @param array<string, mixed> $criteria each column's name, and the value it must equal
     */
    public function whereEquals(array $criteria): static
    {
        return $criteria === [] ? $this : $this->where(Expression::equals($criteria));
    }

    /** Alias of {@see where()} for readability when AND-composing multiple predicates. */
    public function andWhere(ExpressionInterface $condition): static
    {
        return $this->where($condition);
    }

    /** Add a `WHERE` predicate, OR-composing with the existing condition. */
    public function orWhere(ExpressionInterface $condition): static
    {
        $this->where = $this->where === null ? $condition : Expression::or($this->where, $condition);

        return $this;
    }

    /**
     * Append `GROUP BY` expressions. Strings become column references;
     * `Grouping` expressions (`Expr::rollup/cube/groupingSets`) pass through.
     *
     * @param ExpressionInterface|string ...$expressions
     */
    public function groupBy(mixed ...$expressions): static
    {
        foreach ($expressions as $expression) {
            $this->groupBy[] = $expression instanceof ExpressionInterface
                ? $expression
                : Expression::ref((string) $expression);
        }

        return $this;
    }

    /**
     * Add a `HAVING` predicate. Successive calls AND-compose; use {@see orHaving()} to OR-compose
     * instead.
     */
    public function having(ExpressionInterface $condition): static
    {
        $this->having = $this->having === null ? $condition : Expression::and($this->having, $condition);

        return $this;
    }

    /** Add a `HAVING` predicate, OR-composing with the existing condition. */
    public function orHaving(ExpressionInterface $condition): static
    {
        $this->having = $this->having === null ? $condition : Expression::or($this->having, $condition);

        return $this;
    }

    /**
     * Append an `ORDER BY` entry with optional direction and NULL placement.
     *
     * @param ExpressionInterface|string $expression a column name or an expression
     */
    public function orderBy(mixed $expression, SortDirection $direction = SortDirection::ASC, ?NullsPlacement $nulls = null): static
    {
        $this->orderBy[] = new Order($expression, $direction, $nulls);

        return $this;
    }

    /**
     * Set `LIMIT n` on the result.
     *
     * @throws InvalidArgumentException when `$limit` is negative
     */
    public function limit(int $limit): static
    {
        if ($limit < 0) {
            throw new InvalidArgumentException('LIMIT must be zero or greater.');
        }
        $this->limit = $limit;

        return $this;
    }

    /**
     * Set `OFFSET n` on the result.
     *
     * @throws InvalidArgumentException when `$offset` is negative
     */
    public function offset(int $offset): static
    {
        if ($offset < 0) {
            throw new InvalidArgumentException('OFFSET must be zero or greater.');
        }
        $this->offset = $offset;

        return $this;
    }

    /**
     * Keep the rows that sort after a cursor in the `ORDER BY`, for keyset pagination: a page starts
     * after the last row of the page before it, where an `OFFSET` reads every row before the page
     * and discards them.
     *
     * The cursor holds that last row's value of each column the `ORDER BY` sorts on, keyed by the
     * column and in the same order. When the columns all sort one way, the condition compares two
     * rows, `((created_at, id) > (?, ?))`, with `<` for a descending order. A row comparison has a
     * single direction, so when they do not, it compares column by column:
     * `((a > ?) OR ((a = ?) AND (b < ?)))`. The condition AND-composes with the existing one.
     *
     * A value is read as a value predicate reads its own: an expression as it is, a `Select` or a
     * `Set` as a subquery, and anything else bound under `prepare()`.
     *
     * It reads the `ORDER BY` as it stands, so it comes after {@see orderBy()}. The columns should be
     * `NOT NULL`, as no comparison matches a `NULL`, and unique together, or the rows that tie with
     * the cursor's row are skipped.
     *
     * @param array<string, mixed> $cursor the last row's value of each `ORDER BY` column, keyed by it
     *
     * @throws LogicException           when the query has no `ORDER BY`, or has `DISTINCT ON`
     * @throws InvalidArgumentException when a term sorts on an expression rather than a column or
     *                                  places NULLs, when the cursor's keys are not the `ORDER BY`
     *                                  columns in order, or when a value is null
     */
    public function seekAfter(array $cursor): static
    {
        if (!$this->distinctOn->isEmpty()) {
            throw new LogicException(self::SEEKING_DISTINCT_ON);
        }

        if ($this->orderBy->isEmpty()) {
            throw new LogicException('seekAfter() follows the ORDER BY, and the query has none: call orderBy() first.');
        }

        $columns = [];
        $descending = [];
        foreach ($this->orderBy as $order) {
            if (!$order->expression instanceof ColumnRef) {
                throw new InvalidArgumentException('seekAfter() keys the cursor by the columns the ORDER BY sorts on, and it sorts on an expression.');
            }

            if ($order->nullsPlacement !== null) {
                throw new InvalidArgumentException(sprintf('The ORDER BY places the NULLs of %s, which seekAfter() cannot follow, as no comparison matches a NULL.', $order->expression->name));
            }

            $columns[] = $order->expression;
            $descending[] = $order->direction === SortDirection::DESC;
        }

        $names = array_map(static fn (ColumnRef $column): string => $column->name, $columns);
        if (array_keys($cursor) !== $names) {
            throw new InvalidArgumentException(sprintf(
                'The cursor is keyed by %s, and the ORDER BY sorts on %s: seekAfter() takes a value for each of those columns, keyed by it, in that order.',
                $cursor === [] ? 'nothing' : implode(', ', array_keys($cursor)),
                implode(', ', $names)
            ));
        }

        $values = [];
        foreach ($cursor as $column => $value) {
            if ($value === null) {
                throw new InvalidArgumentException(sprintf('The cursor holds a null for %s, which no comparison matches.', $column));
            }

            $values[] = match (true) {
                $value instanceof Select, $value instanceof Set => Expression::subquery($value),
                $value instanceof ExpressionInterface => $value,
                default => Expression::val($value),
            };
        }

        $this->seeking = true;

        // The columns sort one way when some ascend or some descend, but not both.
        $someDescend = in_array(true, $descending, true);
        $someAscend = in_array(false, $descending, true);

        if (count($columns) > 1 && $someDescend !== $someAscend) {
            $row = new Row(...$columns);
            $cursorRow = new Row(...$values);

            return $this->where($someDescend ? Expression::lt($row, $cursorRow) : Expression::gt($row, $cursorRow));
        }

        $alternatives = [];
        foreach ($columns as $index => $column) {
            $terms = [];
            for ($before = 0; $before < $index; ++$before) {
                $terms[] = Expression::eq($columns[$before], $values[$before]);
            }
            $terms[] = $descending[$index] ? Expression::lt($column, $values[$index]) : Expression::gt($column, $values[$index]);
            $alternatives[] = Expression::and(...$terms);
        }

        return $this->where(Expression::or(...$alternatives));
    }

    /**
     * Lock each row the query reads until the transaction ends, so that no other transaction
     * updates, deletes or locks it: `FOR UPDATE`.
     *
     * The rows of every table the query reads, or of the tables named, each as the FROM clause names
     * it: by its alias where it has one. Naming them is `FOR UPDATE OF`, which only PostgreSQL has.
     * Each call replaces the locking clause, so {@see noWait()} or {@see skipLocked()} goes after it.
     *
     * @param string ...$tables the tables whose rows to lock; every table when none is given
     *
     * @throws InvalidArgumentException when a table is empty or carries a schema
     */
    public function forUpdate(string ...$tables): static
    {
        $this->lock = new Lock(LockStrength::Update, $tables);

        return $this;
    }

    /**
     * Lock each row the query reads until the transaction ends, so that other transactions read and
     * share-lock it and none updates or deletes it: `FOR SHARE`, which MariaDB writes
     * `LOCK IN SHARE MODE`.
     *
     * The tables are named, and the clause replaced, as {@see forUpdate()} does.
     *
     * @param string ...$tables the tables whose rows to lock; every table when none is given
     *
     * @throws InvalidArgumentException when a table is empty or carries a schema
     */
    public function forShare(string ...$tables): static
    {
        $this->lock = new Lock(LockStrength::Share, $tables);

        return $this;
    }

    /**
     * Fail at once on a row another transaction holds, rather than wait for it to end: `NOWAIT`. It
     * replaces a {@see skipLocked()}.
     *
     * @throws LogicException when the query locks no row
     */
    public function noWait(): static
    {
        $this->lock = $this->locking('noWait()')->waiting(WaitPolicy::NoWait);

        return $this;
    }

    /**
     * Leave out each row another transaction holds, rather than wait for it to end: `SKIP LOCKED`,
     * which lets several workers each take rows of a queue that no other has taken. MariaDB has it
     * from 10.6. It replaces a {@see noWait()}.
     *
     * @throws LogicException when the query locks no row
     */
    public function skipLocked(): static
    {
        $this->lock = $this->locking('skipLocked()')->waiting(WaitPolicy::SkipLocked);

        return $this;
    }

    /**
     * Drop the projections, so that {@see select()} starts the list again. With none, the statement
     * selects `*`.
     */
    public function resetSelect(): static
    {
        $this->columns->clear();

        return $this;
    }

    /** Drop the `WHERE` condition, so that {@see where()} starts it again. */
    public function resetWhere(): static
    {
        $this->where = null;
        $this->seeking = false;

        return $this;
    }

    /** Drop the `DISTINCT ON` expressions, so that {@see distinctOn()} starts the list again. */
    public function resetDistinctOn(): static
    {
        $this->distinctOn->clear();

        return $this;
    }

    /** Drop the `GROUP BY` expressions, so that {@see groupBy()} starts the list again. */
    public function resetGroupBy(): static
    {
        $this->groupBy->clear();

        return $this;
    }

    /** Drop the `HAVING` condition, so that {@see having()} starts it again. */
    public function resetHaving(): static
    {
        $this->having = null;

        return $this;
    }

    /**
     * Drop the `ORDER BY` entries, so that {@see orderBy()} starts the list again: for a count,
     * which has nothing to sort, or for the same rows sorted another way.
     */
    public function resetOrderBy(): static
    {
        $this->orderBy->clear();

        return $this;
    }

    /** Drop the `LIMIT`. */
    public function resetLimit(): static
    {
        $this->limit = null;

        return $this;
    }

    /** Drop the `OFFSET`. */
    public function resetOffset(): static
    {
        $this->offset = null;

        return $this;
    }

    /** Drop the locking clause. */
    public function resetLock(): static
    {
        $this->lock = null;

        return $this;
    }

    /**
     * Render this statement with a specific dialect.
     */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderSelect($this);
    }

    /**
     * Render this statement in bind mode for the given dialect.
     *
     * @param Dialect $dialect the dialect to render with
     */
    public function prepare(Dialect $dialect): PreparedStatement
    {
        $binder = $dialect->newBinder()->marking();

        return $binder->prepared($dialect->withBinder($binder)->renderSelect($this), $dialect);
    }

    /** The lock a wait policy applies to, which the query must already take. */
    private function locking(string $method): Lock
    {
        return $this->lock ?? throw new LogicException("{$method} says what the lock does about a row another transaction holds, and the query takes no lock: call forUpdate() or forShare() first.");
    }

    /**
     * A copy of the statement without its `ORDER BY`, `LIMIT`, `OFFSET` and lock, which
     * {@see Pageable} reads.
     *
     * A copy that selects `*` and is not `DISTINCT` selects `1` instead. It has the same rows, and
     * MariaDB refuses a derived table with two columns of one name, which `*` over a join gives.
     */
    private function unpaged(): self
    {
        $copy = (clone $this)->resetOrderBy()->resetLimit()->resetOffset()->resetLock();

        return $copy->columns->isEmpty() && !$copy->distinct ? $copy->select(Expression::raw('1')) : $copy;
    }

    /**
     * Copy the lists along with the builder, so that changing the copy leaves the original alone.
     *
     * The lists are collection objects, which PHP's own clone would share between the two.
     */
    public function __clone(): void
    {
        $this->ctes = clone $this->ctes;
        $this->columns = clone $this->columns;
        $this->distinctOn = clone $this->distinctOn;
        $this->joins = clone $this->joins;
        $this->groupBy = clone $this->groupBy;
        $this->orderBy = clone $this->orderBy;
    }

    /** Render this statement in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderSelect($this);
    }
}
