<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\Func as FunctionExpression;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Dialect\Renderer\Common\FunctionExpressionRenderer as BaseFunctionExpressionRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * Renders a {@see FunctionExpression} whose aggregate has a filter with the filter in its argument,
 * as MariaDB has no `FILTER`: `COUNT(CASE WHEN … THEN 1 END)`.
 *
 * The `CASE` gives NULL for a row the condition leaves out, which `COUNT`, `SUM`, `AVG`, `MIN` and
 * `MAX` skip, so each gives what its `FILTER` gives, NULL or 0 over no row included. The filter is
 * refused on any other function, which may not skip a NULL.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class FunctionExpressionRenderer extends BaseFunctionExpressionRenderer
{
    /** The aggregates that skip NULL, which a `CASE` in their argument filters. */
    private const array FILTERABLE = ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'];

    /**
     * `NAME(arguments)`, or, with a filter, `NAME(CASE WHEN … THEN argument END)`.
     *
     * @throws UnsupportedFeatureException when a function other than COUNT, SUM, AVG, MIN or MAX has a filter
     */
    protected function renderCall(FunctionExpression $component): string
    {
        if ($component->filter === null) {
            return parent::renderCall($component);
        }

        if (!in_array($component->name, self::FILTERABLE, true)) {
            throw new UnsupportedFeatureException("MariaDB does not support FILTER; the MariaDB dialect writes it as a CASE in the argument of COUNT, SUM, AVG, MIN, MAX and stringAgg(), which skip the NULL it gives a row the condition leaves out, and not in the argument of {$component->name}(): write the CASE there yourself where {$component->name}() skips NULL too.");
        }

        $arguments = [];

        foreach ($component->arguments as $argument) {
            $condition = $this->dialect->renderExpression($component->filter);
            $value = $argument instanceof ColumnReference && $argument->name === '*' ? '1' : $this->dialect->renderExpression($argument);
            $arguments[] = "CASE WHEN {$condition} THEN {$value} END";
        }

        return $component->name . '(' . implode(', ', $arguments) . ')';
    }
}
