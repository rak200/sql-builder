<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dml\Select;

/**
 * SQL subquery expression that wraps a SELECT statement in parentheses.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Subquery extends Expr
{
    /**
     * Use a SELECT as an expression, optionally under an alias.
     *
     * @param Select      $query SELECT statement to wrap
     * @param null|string $alias Optional alias rendered as `(...) AS alias`.
     */
    public function __construct(
        /** The SELECT this subquery wraps. */
        public readonly Select $query,
        ?string $alias = null
    ) {
        $this->as($alias);
    }
}
