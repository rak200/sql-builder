<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expression\Grouping;
use Rak200\SqlBuilder\Dialect\Renderer\Common\GroupingExpressionRenderer as BaseGroupingExpressionRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite grouping-extension renderer, which always refuses: SQLite has no `ROLLUP`, `CUBE` or
 * `GROUPING SETS`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class GroupingExpressionRenderer extends BaseGroupingExpressionRenderer
{
    /** Refuse the grouping extension. */
    public function render(Grouping $component): string
    {
        throw new UnsupportedFeatureException("SQLite does not support {$component->mode->value}.");
    }
}
