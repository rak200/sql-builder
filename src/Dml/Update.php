<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dml;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Composable;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction as SortDirection;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls as NullsPlacement;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Truth;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Common\Reference\Table as TableReference;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * SQL UPDATE statement builder.
 *
 * Supports the SQL-standard `UPDATE <table> SET ... [WHERE ...]` plus the
 * common dialect extensions:
 * - **FROM** (PostgreSQL) for multi-table UPDATE
 * - **ORDER BY / LIMIT** (MySQL) for bounded UPDATE
 * - **RETURNING** (PostgreSQL, MariaDB, SQLite) to read updated rows
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Update implements PreparableStatement
{
    use Composable;
    use SingleStatement;

    /**
     * Target table reference.
     */
    public private(set) ?TableReference $table = null;

    /**
     * Column-to-value assignments in insertion order.
     *
     * @var array<string, ExpressionInterface>
     */
    public private(set) array $assignments = [];

    /**
     * Additional tables referenced via FROM.
     *
     * @var TableReference[]
     */
    public private(set) array $from = [];

    /**
     * Optional WHERE condition.
     */
    public private(set) ?ExpressionInterface $where = null;

    /**
     * ORDER BY entries.
     *
     * @var Order[]
     */
    public private(set) array $orderBy = [];

    /**
     * Row limit.
     */
    public private(set) ?int $limit = null;

    /**
     * RETURNING expressions.
     *
     * @var ExpressionInterface[]
     */
    public private(set) array $returning = [];

    /** Create a new empty UPDATE builder. */
    public static function create(): self
    {
        return new self();
    }

    /** Set the target table with an optional alias. */
    public function table(string $table, ?string $alias = null): static
    {
        $this->table = new TableReference($table, $alias);

        return $this;
    }

    /**
     * Add a `column = value` assignment to the SET clause.
     *
     * Scalar values are wrapped in {@see Expression::val()}; pre-built
     * expressions (raw SQL, column refs, function calls) pass through.
     */
    public function set(string $column, mixed $value): static
    {
        $this->assignments[$column] = $value instanceof ExpressionInterface
            ? $value
            : Expression::val($value);

        return $this;
    }

    /**
     * Add a `column = value` assignment for each entry of a map, as {@see set()} adds one. An empty
     * map adds none, so the statement still refuses to render without an assignment.
     *
     * The keys are names, which a request may not choose: a map built from one assigns whatever
     * columns it names.
     *
     * @param array<string, mixed> $assignments each column, and the value it is set to
     *
     * @throws InvalidArgumentException when a key is not a column's name
     */
    public function setAll(array $assignments): static
    {
        foreach ($assignments as $column => $value) {
            if (!is_string($column)) {
                throw new InvalidArgumentException("setAll() takes a map of column to value, and key {$column} is not a column's name.");
            }

            $this->set($column, $value);
        }

        return $this;
    }

    /**
     * Append a table the UPDATE reads, which the WHERE joins to the target.
     *
     * PostgreSQL and SQLite write the tables as `UPDATE … FROM`, and MariaDB lists them beside the
     * target, as its multi-table UPDATE does, qualifying each column it sets with the target's alias,
     * or with its name where it has none.
     */
    public function from(string $table, ?string $alias = null): static
    {
        $this->from[] = new TableReference($table, $alias);

        return $this;
    }

    /**
     * Add a `WHERE` predicate, AND-composing with prior calls.
     *
     * @throws InvalidArgumentException when the condition holds for every row, which would change every row
     */
    public function where(ExpressionInterface $condition): static
    {
        self::refuseEveryRow($condition);
        $this->where = $this->where === null ? $condition : Expression::and($this->where, $condition);

        return $this;
    }

    /**
     * Add a `WHERE` predicate that matches each column of a map with its value, AND-composing with
     * prior calls, as {@see Expression::equals()} builds it: every value binds under `prepare()`, a
     * list becomes `IN` and `null` becomes `IS NULL`.
     *
     * @param array<string, mixed> $criteria each column's name, and the value it must equal
     *
     * @throws InvalidArgumentException when the map is empty, which would change every row
     */
    public function whereEquals(array $criteria): static
    {
        if ($criteria === []) {
            throw new InvalidArgumentException('whereEquals() takes at least one column on an UPDATE, which would otherwise change every row.');
        }

        return $this->where(Expression::equals($criteria));
    }

    /** Alias of {@see where()}. */
    public function andWhere(ExpressionInterface $condition): static
    {
        return $this->where($condition);
    }

    /**
     * Add a `WHERE` predicate, OR-composing with prior calls.
     *
     * @throws InvalidArgumentException when the condition holds for every row, which would change every row
     */
    public function orWhere(ExpressionInterface $condition): static
    {
        self::refuseEveryRow($condition);
        $this->where = $this->where === null ? $condition : Expression::or($this->where, $condition);

        return $this;
    }

    /** Append an `ORDER BY` entry (MySQL / MariaDB extension on UPDATE). */
    public function orderBy(
        ExpressionInterface|string $expression,
        SortDirection $direction = SortDirection::ASC,
        ?NullsPlacement $nulls = null
    ): static {
        $this->orderBy[] = new Order($expression, $direction, $nulls);

        return $this;
    }

    /**
     * Set `LIMIT n` (MySQL / MariaDB extension on UPDATE).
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

    /** Append `RETURNING` expressions (PostgreSQL, MariaDB ≥ 13.0, SQLite ≥ 3.35). */
    public function returning(ExpressionInterface|string ...$expressions): static
    {
        foreach ($expressions as $expression) {
            $this->returning[] = $expression instanceof ExpressionInterface
                ? $expression
                : Expression::col($expression);
        }

        return $this;
    }

    /**
     * Render this statement with a specific dialect.
     */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderUpdate($this);
    }

    /**
     * Render this statement in bind mode for the given dialect.
     *
     * @param Dialect $dialect the dialect to render with
     */
    public function prepare(Dialect $dialect): PreparedStatement
    {
        $binder = $dialect->newBinder()->marking();

        return $binder->prepared($dialect->withBinder($binder)->renderUpdate($this), $dialect);
    }

    /**
     * Refuse a condition that holds for every row, as an {@see Expression::and()} of no terms does,
     * or an {@see Expression::or()} that one of those settles: on an UPDATE, it would change every row.
     *
     * A filter list on a write that comes back empty is a mistake to stop, as an empty map given to
     * {@see whereEquals()} is.
     *
     * @throws InvalidArgumentException when the condition holds for every row
     */
    private static function refuseEveryRow(ExpressionInterface $condition): void
    {
        if ($condition instanceof Truth && $condition->holds) {
            throw new InvalidArgumentException('The condition holds for every row, as an Expr::and() of no terms does, and on an UPDATE would change every row.');
        }
    }

    /**
     * Render this statement in the default dialect.
     *
     * @throws InvalidArgumentException when the target table or assignments are missing
     */
    public function __toString(): string
    {
        return Dialect::default()->renderUpdate($this);
    }
}
