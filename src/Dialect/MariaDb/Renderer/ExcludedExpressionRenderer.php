<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\Excluded as ExcludedExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ExcludedExpressionRenderer as BaseExcludedExpressionRenderer;

/**
 * Renders an {@see ExcludedExpression} as `VALUES(column)`: the value the row that met a duplicate
 * key would have inserted, as `ON DUPLICATE KEY UPDATE` reads it. MariaDB has no `EXCLUDED` row.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ExcludedExpressionRenderer extends BaseExcludedExpressionRenderer
{
    /** Render the value the duplicate row would have inserted. */
    public function render(ExcludedExpression $component): string
    {
        return 'VALUES(' . $this->dialect->quoteSingleIdentifier($component->column) . ')';
    }
}
