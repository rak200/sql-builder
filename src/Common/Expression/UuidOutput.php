<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * Marker wrapping a column reference whose stored value should be decoded
 * back to a text UUID when projected by `SELECT`.
 *
 * Each dialect's renderer decides what to wrap around the inner expression:
 * - Default / PostgreSQL emit the inner verbatim (UUIDs are stored as text
 *   natively).
 * - MariaDB / MySQL decodes it with `HEX()`, restoring the hyphens, because
 *   UUIDs are simulated as `BINARY(16)` on those engines. The alias of the
 *   wrapped `Column`, or its own name when it has none, is hoisted onto the
 *   outer SQL so the projected column name stays consistent. MariaDB's own
 *   `UUID` reads as text, and is left as it is.
 *
 * Use {@see Expr::uuidColumn()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class UuidOutput extends Expr
{
    /**
     * Mark a projected expression as a UUID column to read back as text.
     *
     * @param ExpressionInterface $inner column expression whose UUID-typed value
     *                                   should be decoded back to text on projection
     */
    public function __construct(
        /** The wrapped expression, usually a column reference. */
        public readonly ExpressionInterface $inner
    ) {}
}
