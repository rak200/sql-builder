<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\JsonHasKey as JsonHasKeyExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see JsonHasKeyExpression} as the JSON at its path, tested with `IS NOT NULL`, which
 * serves every dialect: each reads a JSON `null` as the JSON text `null` and a missing key as NULL.
 *
 * PostgreSQL's `?` would test a key too, but PDO takes a lone `?` for a placeholder, and the
 * operator also finds a string among an array's elements, where no other engine finds a key.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonHasKeyExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the test, and the alias where the expression is projected. */
    public function render(JsonHasKeyExpression $component): string
    {
        $sql = '(' . $this->dialect->renderExpression($component->json) . ' IS NOT NULL)';

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
