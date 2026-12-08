<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Unary as UnaryExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see UnaryExpression} as `OP (operand)` with optional alias.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UnaryExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a prefix operator and its operand. */
    public function render(UnaryExpression $component): string
    {
        $sql = sprintf(
            '%s (%s)',
            $component->operator->value,
            $this->dialect->renderExpression($component->operand)
        );

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
