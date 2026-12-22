<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * The `FILTER (WHERE …)` of an aggregate, which {@see Func} and {@see StringAgg} take.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
trait Filterable
{
    /** The condition a row meets to be aggregated, or null to aggregate every row of the group. */
    public private(set) ?ExpressionInterface $filter = null;

    /**
     * Aggregate only the rows that meet a condition: `FILTER (WHERE …)`, AND-composed with the
     * condition of an earlier call.
     *
     * MariaDB has no `FILTER`. Its dialect moves the condition into the argument, as a `CASE` that
     * gives NULL for a row the condition leaves out, which `COUNT`, `SUM`, `AVG`, `MIN`, `MAX` and
     * {@see Expr::stringAgg()} skip, and refuses the condition on any other function.
     */
    public function filter(ExpressionInterface $condition): static
    {
        $this->filter = $this->filter === null ? $condition : Expr::and($this->filter, $condition);

        return $this;
    }
}
