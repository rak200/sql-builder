<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Enum\Operator\Unary as UnaryOperator;
use Rak200\SqlBuilder\Common\Expression\Unary as UnaryExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UnaryExpressionRenderer as BaseUnaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite unary expression renderer.
 *
 * Refuses `ANY`, `SOME` and `ALL`, which SQLite has no form of. A subquery that selects a `MIN()` or
 * a `MAX()` says the same of an ordered comparison, and `IN` or `NOT IN` of an equality.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UnaryExpressionRenderer extends BaseUnaryExpressionRenderer
{
    /** Render a prefix operator and its operand, refusing the three that compare with every row. */
    public function render(UnaryExpression $component): string
    {
        if (in_array($component->operator, [UnaryOperator::Any, UnaryOperator::Some, UnaryOperator::All], true)) {
            throw new UnsupportedFeatureException("SQLite does not support {$component->operator->value}; compare with a subquery that selects a MIN() or a MAX().");
        }

        return parent::render($component);
    }
}
