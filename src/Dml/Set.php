<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dml;

use InvalidArgumentException;
use Rak200\Collections\Vector;
use Rak200\SqlBuilder\Common\Composable;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction as SortDirection;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls as NullsPlacement;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * SQL set operation builder for UNION, EXCEPT and INTERSECT queries, each of which keeps its
 * duplicate rows with ALL.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Set implements PreparableStatement
{
    use Composable;
    use Pageable;
    use SingleStatement;

    /** UNION set operator. */
    public const string UNION = 'UNION';

    /** UNION ALL set operator (preserves duplicates). */
    public const string UNION_ALL = 'UNION ALL';

    /** EXCEPT set operator. */
    public const string EXCEPT = 'EXCEPT';

    /** EXCEPT ALL set operator: each copy of a row in the operand removes one copy from the running result. */
    public const string EXCEPT_ALL = 'EXCEPT ALL';

    /** INTERSECT set operator. */
    public const string INTERSECT = 'INTERSECT';

    /** INTERSECT ALL set operator: a row is kept as many times as the side with fewer copies holds it. */
    public const string INTERSECT_ALL = 'INTERSECT ALL';

    /**
     * Registered set operations.
     *
     * @var array<int, array{type: null|string, query: Select|Set}>
     */
    public private(set) array $operations = [];

    /**
     * ORDER BY entries applied to the full result.
     *
     * @var Vector<Order>
     */
    public readonly Vector $orderBy;

    /**
     * Row limit for the combined result.
     */
    public private(set) ?int $limit = null;

    /**
     * Row offset for the combined result.
     */
    public private(set) ?int $offset = null;

    private function __construct()
    {
        $this->orderBy = Vector::of(Order::class);
    }

    /** Start a new set with the given query as the first operand. */
    public static function create(Select|Set $query): self
    {
        $set = new self();
        $set->operations[] = ['type' => null, 'query' => $query];

        return $set;
    }

    /** Append `UNION` (or `UNION ALL` when `$all` is true). */
    public function union(Select|Set $query, bool $all = false): static
    {
        $this->operations[] = [
            'type' => $all ? self::UNION_ALL : self::UNION,
            'query' => $query,
        ];

        return $this;
    }

    /**
     * Append `EXCEPT` — rows in the running result that are not in `$query`.
     *
     * With `$all`, `EXCEPT ALL` keeps duplicates: each copy of a row in `$query` removes one copy
     * from the running result. MariaDB has it from 10.5, and SQLite has no form of it.
     */
    public function except(Select|Set $query, bool $all = false): static
    {
        $this->operations[] = ['type' => $all ? self::EXCEPT_ALL : self::EXCEPT, 'query' => $query];

        return $this;
    }

    /**
     * Append `INTERSECT` — rows that are in both the running result and `$query`.
     *
     * With `$all`, `INTERSECT ALL` keeps duplicates: a row is kept as many times as the side with
     * fewer copies holds it. MariaDB has it from 10.5, and SQLite has no form of it.
     */
    public function intersect(Select|Set $query, bool $all = false): static
    {
        $this->operations[] = ['type' => $all ? self::INTERSECT_ALL : self::INTERSECT, 'query' => $query];

        return $this;
    }

    /**
     * Append an `ORDER BY` entry applied to the combined result.
     *
     * @param ExpressionInterface|string $expression a column name or an expression
     */
    public function orderBy(mixed $expression, SortDirection $direction = SortDirection::ASC, ?NullsPlacement $nulls = null): static
    {
        $this->orderBy[] = new Order($expression, $direction, $nulls);

        return $this;
    }

    /**
     * Set `LIMIT n` on the combined result.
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
     * Set `OFFSET n` on the combined result.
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
     * Render this statement with a specific dialect.
     */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderSet($this);
    }

    /**
     * Render this statement in bind mode for the given dialect.
     *
     * @param Dialect $dialect the dialect to render with
     */
    public function prepare(Dialect $dialect): PreparedStatement
    {
        $binder = $dialect->newBinder()->marking();

        return $binder->prepared($dialect->withBinder($binder)->renderSet($this), $dialect);
    }

    /** A copy of the statement without its `ORDER BY`, `LIMIT` and `OFFSET`, which {@see Pageable} reads. */
    private function unpaged(): self
    {
        $copy = clone $this;
        $copy->orderBy->clear();
        $copy->limit = null;
        $copy->offset = null;

        return $copy;
    }

    /**
     * Copy the lists along with the builder, so that changing the copy leaves the original alone.
     *
     * The lists are collection objects, which PHP's own clone would share between the two.
     */
    public function __clone(): void
    {
        $this->orderBy = clone $this->orderBy;
    }

    /** Render this statement in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderSet($this);
    }
}
