<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\StringAgg as StringAggExpression;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see StringAggExpression} as `STRING_AGG(x, ', ' ORDER BY …) FILTER (WHERE …)`, which
 * PostgreSQL takes, with the separator always a literal.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class StringAggExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the aggregate, and the alias where the expression is projected. */
    public function render(StringAggExpression $component): string
    {
        $sql = $this->renderAggregate($component);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** `STRING_AGG(x, separator ORDER BY …) FILTER (WHERE …)`. */
    protected function renderAggregate(StringAggExpression $component): string
    {
        return 'STRING_AGG(' . $this->renderValue($component) . ', ' . $this->dialect->quoteValue($component->separator)
            . $this->renderOrderBy($component) . ')' . $this->renderFilter($component);
    }

    /** The value each row contributes. */
    protected function renderValue(StringAggExpression $component): string
    {
        return $this->dialect->renderExpression($component->expression);
    }

    /** ` ORDER BY …` inside the aggregate, or nothing when it has no order. */
    protected function renderOrderBy(StringAggExpression $component): string
    {
        if ($component->orderBy === []) {
            return '';
        }

        return ' ORDER BY ' . implode(', ', array_map(fn (Order $order): string => $this->dialect->renderOrder($order), $component->orderBy));
    }

    /** ` FILTER (WHERE …)`, or nothing when the aggregate reads every row. */
    protected function renderFilter(StringAggExpression $component): string
    {
        if ($component->filter === null) {
            return '';
        }

        return ' FILTER (WHERE ' . $this->dialect->renderExpression($component->filter) . ')';
    }
}
