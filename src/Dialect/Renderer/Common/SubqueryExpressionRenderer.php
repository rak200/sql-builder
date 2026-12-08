<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Subquery as SubqueryExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see SubqueryExpression} as `(SELECT ...)` with optional alias.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SubqueryExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a subquery used as an expression. */
    public function render(SubqueryExpression $component): string
    {
        $sql = '(' . $this->dialect->renderSelect($component->query) . ')';

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
