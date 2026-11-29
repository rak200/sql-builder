<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common;

use Rak200\SqlBuilder\Common\Enum\Sort\Direction as SortDirection;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls as NullsPlacement;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * SQL ORDER BY entry with optional direction and NULL placement.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Order
{
    /**
     * The column or expression to order by.
     */
    public readonly ExpressionInterface $expression;

    /**
     * Order by a column or an expression, in a direction, with an optional NULL placement.
     *
     * @param ExpressionInterface|string $expression     column name or expression to sort by
     * @param SortDirection              $direction      sort direction; defaults to ASC
     * @param null|NullsPlacement        $nullsPlacement optional NULL placement
     */
    public function __construct(
        ExpressionInterface|string $expression,
        /** The sort direction. */
        public readonly SortDirection $direction = SortDirection::ASC,
        /** Where NULLs sort, or null to leave it to the database. */
        public private(set) ?NullsPlacement $nullsPlacement = null
    ) {
        $this->expression = $expression instanceof ExpressionInterface
            ? $expression
            : Expression::ref($expression);
    }

    /**
     * Place NULL values before non-NULL values in the sort order.
     */
    public function nullsFirst(): static
    {
        $this->nullsPlacement = NullsPlacement::FIRST;

        return $this;
    }

    /**
     * Place NULL values after non-NULL values in the sort order.
     */
    public function nullsLast(): static
    {
        $this->nullsPlacement = NullsPlacement::LAST;

        return $this;
    }

    /**
     * Render this entry with a specific dialect.
     */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderOrder($this);
    }

    /**
     * Return the SQL representation of this ORDER BY entry.
     */
    public function __toString(): string
    {
        return Dialect::default()->renderOrder($this);
    }
}
