<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Enum\GroupingMode;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnRef;

/**
 * `GROUP BY` extension expression — `ROLLUP (...)`, `CUBE (...)`,
 * or `GROUPING SETS ((...), (...))`.
 *
 * Items are normalised on construction:
 * - An `ExpressionInterface` is kept as-is.
 * - A string becomes a {@see ColumnRef}.
 * - An `array` becomes a sub-tuple — rendered as `(col1, col2, ...)`.
 *   For `GROUPING SETS`, empty arrays are valid and render as `()`
 *   (the SQL grand-total grouping).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Grouping extends Expr
{
    /**
     * The normalised items: an array is a sub-tuple, as GROUPING SETS uses, and anything else a bare
     * expression.
     *
     * @var array<int, array<int, ExpressionInterface>|ExpressionInterface>
     */
    public readonly array $items;

    /**
     * Build a ROLLUP, CUBE or GROUPING SETS expression for GROUP BY.
     *
     * @param GroupingMode                                                 $mode     the grouping extension keyword
     * @param array<ExpressionInterface|string>|ExpressionInterface|string ...$items Items to group by; strings become column refs,
     *                                                                               arrays become sub-tuples for GROUPING SETS.
     */
    public function __construct(
        /** Which grouping extension this is. */
        public readonly GroupingMode $mode,
        mixed ...$items
    ) {
        $normalised = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $tuple = [];
                foreach ($item as $element) {
                    $tuple[] = $element instanceof ExpressionInterface ? $element : new ColumnRef((string) $element);
                }
                $normalised[] = $tuple;

                continue;
            }
            $normalised[] = $item instanceof ExpressionInterface ? $item : new ColumnRef((string) $item);
        }

        $this->items = $normalised;
    }
}
