<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\JsonContains as JsonContainsExpression;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see JsonContainsExpression} as PostgreSQL tests it, `(x @> CAST(? AS JSONB))`, with
 * the scalar given as JSON text, a value that binds like any other.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonContainsExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the test, and the alias where the expression is projected. */
    public function render(JsonContainsExpression $component): string
    {
        $sql = $this->renderContains($component);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** `(x @> CAST(? AS JSONB))`. */
    protected function renderContains(JsonContainsExpression $component): string
    {
        return '(' . $this->dialect->renderExpression($component->json) . ' @> CAST('
            . $this->dialect->renderExpression(new Value($component->jsonValue())) . ' AS JSONB))';
    }
}
