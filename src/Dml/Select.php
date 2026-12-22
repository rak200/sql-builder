<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dml;

use InvalidArgumentException;
use Rak200\Collections\Vector;
use Rak200\SqlBuilder\Common\Composable;
use Rak200\SqlBuilder\Common\Enum\JoinType;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction as SortDirection;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls as NullsPlacement;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Join;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Reference\Table as TableReference;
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
final class Select implements ExpressionInterface
{
    use Composable;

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

    /** Start an empty SELECT; {@see create()} is the fluent way in. */
    public function __construct()
    {
        $this->ctes = Vector::of(Cte::class);
        $this->columns = Vector::of(ExpressionInterface::class);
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
        $binder = $dialect->newBinder();
        $sql = $dialect->withBinder($binder)->renderSelect($this);

        return new PreparedStatement($sql, $binder->values(), $binder->positions(), $dialect);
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
