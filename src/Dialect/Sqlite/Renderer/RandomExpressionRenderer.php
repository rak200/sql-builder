<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expression\Random as RandomExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RandomExpressionRenderer as BaseRandomExpressionRenderer;

/**
 * Renders a {@see RandomExpression} scaled from SQLite's `RANDOM()`, a 64-bit integer, into the
 * range from 0, inclusive, to 1, exclusive, that the other engines give.
 *
 * The remainder by 2^53 comes first, so `ABS()` never meets the smallest integer, whose absolute
 * value overflows; each of the 2^53 results comes from as many integers, and divides into a double
 * exactly.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class RandomExpressionRenderer extends BaseRandomExpressionRenderer
{
    /** `(ABS(RANDOM() % 2^53) / 2^53)`. */
    protected function renderRandom(): string
    {
        return '(ABS(RANDOM() % 9007199254740992) / 9007199254740992.0)';
    }
}
