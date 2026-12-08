<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Binary as BinaryExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see BinaryExpression} as `(left op right)` with optional alias.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class BinaryExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render two operands joined by an operator. */
    public function render(BinaryExpression $component): string
    {
        $sql = sprintf(
            '(%s %s %s)',
            $this->dialect->renderExpression($component->left),
            $component->operator->value,
            $this->dialect->renderExpression($component->right)
        );

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
