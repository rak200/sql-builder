<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOp;
use Rak200\SqlBuilder\Common\Enum\Operator\Math;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * SQL binary expression combining two operands with an operator
 * (e.g. `a = b`, `x AND y`, `price + tax`).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Binary extends Expr
{
    /**
     * Combine two operands with a comparison, logical or arithmetic operator.
     *
     * @param ExpressionInterface $left     left-hand operand
     * @param BinaryOp|Math       $operator predicate (`=`, `<`, `AND`, …) or arithmetic (`+`, `*`, …) operator
     * @param ExpressionInterface $right    right-hand operand
     */
    public function __construct(
        /** The left-hand operand. */
        public readonly ExpressionInterface $left,
        /** The operator between the operands. */
        public readonly BinaryOp|Math $operator,
        /** The right-hand operand. */
        public readonly ExpressionInterface $right
    ) {}
}
