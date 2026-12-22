<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\DateAdd as DateAddExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\DateAddExpressionRenderer as BaseDateAddExpressionRenderer;

/**
 * Renders a {@see DateAddExpression} as `DATE_ADD(x, INTERVAL n unit)`, which keeps a `DATE` a
 * `DATE` when the unit is a day, a month or a year.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DateAddExpressionRenderer extends BaseDateAddExpressionRenderer
{
    /** `DATE_ADD(x, INTERVAL n unit)`. */
    protected function renderDateAdd(DateAddExpression $component): string
    {
        return 'DATE_ADD(' . $this->dialect->renderExpression($component->expression) . ', INTERVAL '
            . $this->dialect->renderExpression($component->amount) . ' ' . $component->unit->value . ')';
    }
}
