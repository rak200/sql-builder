<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\DateAdd as DateAddExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see DateAddExpression} as `(x + n * INTERVAL '1' DAY)`, the standard's interval, which
 * PostgreSQL takes.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DateAddExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the moved date, and the alias where the expression is projected. */
    public function render(DateAddExpression $component): string
    {
        $sql = $this->renderDateAdd($component);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** `(x + n * INTERVAL '1' unit)`. */
    protected function renderDateAdd(DateAddExpression $component): string
    {
        return '(' . $this->dialect->renderExpression($component->expression) . ' + '
            . $this->dialect->renderExpression($component->amount) . " * INTERVAL '1' " . $component->unit->value . ')';
    }
}
