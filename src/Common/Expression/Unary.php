<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Enum\Operator\Unary as UnaryOp;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * Unary SQL expression with a single operand and an operator.
 *
 * Examples: NOT, EXISTS, IS NULL, etc.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class Unary extends Expr
{
    /**
     * Apply a prefix operator to one operand.
     *
     * @param UnaryOp             $operator unary operator (`NOT`, `IS NULL`, `IS NOT NULL`, …)
     * @param ExpressionInterface $operand  expression the operator applies to
     */
    public function __construct(
        /** The prefix operator. */
        public readonly UnaryOp $operator,
        /** The expression the operator applies to. */
        public readonly ExpressionInterface $operand
    ) {}
}
