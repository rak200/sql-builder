<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expression\StringAgg as StringAggExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\StringAggExpressionRenderer as BaseStringAggExpressionRenderer;

/**
 * Renders a {@see StringAggExpression} as `GROUP_CONCAT(x, ', ' ORDER BY …) FILTER (WHERE …)`.
 *
 * SQLite takes an `ORDER BY` inside an aggregate from 3.44, and an older SQLite rejects it as a
 * syntax error; `GROUP_CONCAT()` without one, and the filter, run from 3.39.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class StringAggExpressionRenderer extends BaseStringAggExpressionRenderer
{
    /** `GROUP_CONCAT(x, separator ORDER BY …) FILTER (WHERE …)`. */
    protected function renderAggregate(StringAggExpression $component): string
    {
        return 'GROUP_CONCAT(' . $this->renderValue($component) . ', ' . $this->dialect->quoteValue($component->separator)
            . $this->renderOrderBy($component) . ')' . $this->renderFilter($component);
    }
}
