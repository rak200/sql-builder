<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Row as RowExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see RowExpression}, with optional alias.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class RowExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a row value as its items in parentheses, `(a, b)`. */
    public function render(RowExpression $component): string
    {
        $sql = '(' . implode(', ', array_map($this->dialect->renderExpression(...), $component->items)) . ')';

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
