<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * SQL subquery expression that wraps a SELECT statement, or a set operation, in parentheses.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Subquery extends Expr
{
    /**
     * Use a SELECT, or a set operation, as an expression, optionally under an alias.
     *
     * @param Select|Set  $query the SELECT or the set operation to wrap
     * @param null|string $alias Optional alias rendered as `(...) AS alias`.
     */
    public function __construct(
        /** The SELECT, or the set operation, this subquery wraps. */
        public readonly Select|Set $query,
        ?string $alias = null
    ) {
        $this->as($alias);
    }
}
