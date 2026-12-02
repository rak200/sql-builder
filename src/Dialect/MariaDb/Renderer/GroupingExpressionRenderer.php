<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Enum\GroupingMode;
use Rak200\SqlBuilder\Common\Expression\Grouping;
use Rak200\SqlBuilder\Dialect\Renderer\Common\GroupingExpressionRenderer as BaseGroupingExpressionRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB grouping-extension renderer.
 *
 * Refuses every `ROLLUP`, `CUBE` and `GROUPING SETS` that reaches it. MariaDB has no form of the
 * last two, and reads `ROLLUP (…)` as a call to a function of that name. Its own form,
 * `GROUP BY a, b WITH ROLLUP`, belongs to the whole clause rather than to one expression in it,
 * so {@see SelectRenderer} renders it, and a ROLLUP reaches this renderer only where that form
 * cannot say the same thing.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class GroupingExpressionRenderer extends BaseGroupingExpressionRenderer
{
    /** Refuse the grouping extension, naming where MariaDB has a form of it. */
    public function render(Grouping $component): string
    {
        throw new UnsupportedFeatureException(match ($component->mode) {
            GroupingMode::Rollup => 'MariaDB supports ROLLUP only as the whole GROUP BY, over plain '
                . 'expressions, where it renders as WITH ROLLUP.',
            GroupingMode::Cube => 'MariaDB does not support CUBE.',
            GroupingMode::Sets => 'MariaDB does not support GROUPING SETS.',
        });
    }
}
