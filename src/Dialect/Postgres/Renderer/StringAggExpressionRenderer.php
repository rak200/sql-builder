<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Common\Expression\StringAgg as StringAggExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\StringAggExpressionRenderer as BaseStringAggExpressionRenderer;

/**
 * Renders a {@see StringAggExpression} with its value cast to `TEXT`: PostgreSQL's `STRING_AGG()`
 * takes only text, and rejects an integer column.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class StringAggExpressionRenderer extends BaseStringAggExpressionRenderer
{
    /** The value each row contributes, as text. */
    protected function renderValue(StringAggExpression $component): string
    {
        return 'CAST(' . parent::renderValue($component) . ' AS TEXT)';
    }
}
