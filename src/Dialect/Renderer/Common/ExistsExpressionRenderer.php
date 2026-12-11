<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Exists as ExistsExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders an {@see ExistsExpression} as `EXISTS (subquery)`.
 *
 * The operand is always a subquery, which renders its own parentheses, so `EXISTS` adds none:
 * SQLite rejects the doubled `EXISTS ((SELECT …))` that adding them produced.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ExistsExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render an EXISTS test. */
    public function render(ExistsExpression $component): string
    {
        $sql = sprintf(
            '%s %s',
            $component->operator->value,
            $this->dialect->renderExpression($component->operand)
        );

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
