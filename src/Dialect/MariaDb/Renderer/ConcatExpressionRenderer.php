<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\Concat as ConcatExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ConcatExpressionRenderer as BaseConcatExpressionRenderer;

/**
 * Renders a {@see ConcatExpression} as `CONCAT(a, b)`: MariaDB reads `||` as a logical OR, so
 * `'a' || 'b'` is 0. `CONCAT()` gives NULL when any part is NULL, as `||` does.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ConcatExpressionRenderer extends BaseConcatExpressionRenderer
{
    /**
     * Join the rendered parts with `CONCAT()`.
     *
     * @param non-empty-list<string> $parts
     */
    protected function renderConcat(array $parts): string
    {
        return 'CONCAT(' . implode(', ', $parts) . ')';
    }
}
