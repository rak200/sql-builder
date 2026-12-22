<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Order;

/**
 * The values of a group joined into one text, with a separator between each two: `STRING_AGG()`.
 *
 * MariaDB and SQLite write `GROUP_CONCAT()`. The separator is always written as a literal, as
 * MariaDB takes no other there. PostgreSQL's `STRING_AGG()` takes only text, so its dialect casts
 * the value to `TEXT`. NULL values are skipped, and a group with none but NULL gives NULL.
 *
 * Use {@see Expr::stringAgg()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class StringAgg extends Expr
{
    use Filterable;

    /** The value each row contributes. */
    public readonly ExpressionInterface $expression;

    /**
     * The order the values are joined in, empty for the engine's own.
     *
     * @var list<Order>
     */
    public private(set) array $orderBy = [];

    /** Join the values of a group: an expression, or a column named by a string. */
    public function __construct(
        mixed $expression,
        /** The text between two values, always written as a literal. */
        public readonly string $separator
    ) {
        $this->expression = self::normalize($expression);
    }

    /** Join the values in an order: each call appends to the ORDER BY inside the aggregate. */
    public function orderBy(
        ExpressionInterface|string $expression,
        Direction $direction = Direction::ASC,
        ?Nulls $nulls = null
    ): static {
        $this->orderBy[] = new Order($expression, $direction, $nulls);

        return $this;
    }
}
