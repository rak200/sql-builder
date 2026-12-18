<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;

/**
 * A condition that holds for every row or for none, as an `AND` or an `OR` of no terms does:
 * {@see Expr::and()} with no terms holds for every row, and {@see Expr::or()} with none for no row.
 *
 * It renders as a comparison every engine reads the same way, `(1 = 1)` or `(1 = 0)`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Truth extends Expr
{
    /** Make the condition that holds for every row, or the one that holds for none. */
    public function __construct(
        /** Whether the condition holds for every row; when false, it holds for none. */
        public readonly bool $holds,
    ) {}
}
