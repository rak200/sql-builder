<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * Marker wrapping an expression destined for a UUID column.
 *
 * Used on the value side of INSERT / UPDATE / WHERE comparisons. Each
 * dialect's renderer decides what to wrap around the inner expression:
 * - Default dialect emits the inner verbatim.
 * - PostgreSQL appends `::uuid` when the inner is a literal or a parameter
 *   placeholder.
 * - MariaDB / MySQL converts it with `UNHEX(REPLACE(<inner>, '-', ''))`,
 *   because UUIDs are simulated as `BINARY(16)` on those engines, or casts it as
 *   PostgreSQL does where the dialect keeps them in MariaDB's own `UUID`. Either
 *   way it refuses a literal or a parameter's value that is not a UUID.
 *
 * Use {@see Expr::uuid()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class UuidInput extends Expr
{
    /**
     * Mark a value-side expression as destined for a UUID column.
     *
     * @param ExpressionInterface $inner value-side expression to wrap (literal, parameter, column ref)
     */
    public function __construct(
        /** The wrapped expression: a literal, a parameter or a column reference. */
        public readonly ExpressionInterface $inner
    ) {}
}
