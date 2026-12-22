<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\Random as RandomExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RandomExpressionRenderer as BaseRandomExpressionRenderer;

/**
 * Renders a {@see RandomExpression} as `RAND()`, MariaDB's name for it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class RandomExpressionRenderer extends BaseRandomExpressionRenderer
{
    /** `RAND()`. */
    protected function renderRandom(): string
    {
        return 'RAND()';
    }
}
