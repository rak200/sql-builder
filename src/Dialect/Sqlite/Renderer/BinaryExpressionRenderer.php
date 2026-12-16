<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expression\Binary as BinaryExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\BinaryExpressionRenderer as BaseBinaryExpressionRenderer;

/**
 * SQLite binary expression renderer.
 *
 * Spells the null-safe comparisons `IS` and `IS NOT`, which SQLite takes between any two operands.
 * The standard `IS NOT DISTINCT FROM` and `IS DISTINCT FROM` are later synonyms of the two there.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class BinaryExpressionRenderer extends BaseBinaryExpressionRenderer
{
    /** The operator, with the null-safe comparisons spelled `IS` and `IS NOT`. */
    protected function renderOperator(BinaryExpression $component): string
    {
        return match ($component->operator) {
            BinaryOperator::NullSafeEq => 'IS',
            BinaryOperator::NullSafeNe => 'IS NOT',
            default => parent::renderOperator($component),
        };
    }
}
