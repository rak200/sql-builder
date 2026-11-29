<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Window as WindowSpec;

/**
 * SQL window function expression: `<function> OVER (<window>)`.
 *
 * Wraps a function call ({@see Func}, typically an aggregate or a
 * window-only function such as `ROW_NUMBER`, `RANK`, `LAG`, `LEAD`)
 * with its window specification.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Window extends Expr
{
    /**
     * Evaluate a function over a window: `fn(...) OVER (...)`.
     *
     * @param ExpressionInterface $function inner function call (typically a {@see Func})
     * @param WindowSpec          $window   window specification (PARTITION BY, ORDER BY, frame)
     */
    public function __construct(
        /** The function evaluated over the window. */
        public readonly ExpressionInterface $function,
        /** The window it is evaluated over. */
        public readonly WindowSpec $window
    ) {}
}
