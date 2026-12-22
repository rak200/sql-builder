<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\StringAgg as StringAggExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\StringAggExpressionRenderer as BaseStringAggExpressionRenderer;

/**
 * Renders a {@see StringAggExpression} as `GROUP_CONCAT(x ORDER BY … SEPARATOR ', ')`, whose
 * separator MariaDB takes only as a literal: a placeholder there is a syntax error.
 *
 * MariaDB has no `FILTER`, so a filter becomes a `CASE` that gives NULL for a row it leaves out,
 * which `GROUP_CONCAT()` skips. `GROUP_CONCAT()` truncates its result at `group_concat_max_len`,
 * 1 MiB by default, with a warning and no error.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class StringAggExpressionRenderer extends BaseStringAggExpressionRenderer
{
    /** `GROUP_CONCAT(x ORDER BY … SEPARATOR ', ')`, with the filter in a `CASE`. */
    protected function renderAggregate(StringAggExpression $component): string
    {
        $value = $component->filter === null
            ? $this->renderValue($component)
            : 'CASE WHEN ' . $this->dialect->renderExpression($component->filter) . ' THEN ' . $this->renderValue($component) . ' END';

        return 'GROUP_CONCAT(' . $value . $this->renderOrderBy($component) . ' SEPARATOR '
            . $this->dialect->quoteValue($component->separator) . ')';
    }
}
