<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Common\Expression\Concat as ConcatExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ConcatExpressionRenderer as BaseConcatExpressionRenderer;

/**
 * Renders a {@see ConcatExpression} as `(CAST(a AS TEXT) || b)`: PostgreSQL's `||` takes no two
 * operands of which neither is text, as `1 || 2`, and once the first is text every `||` after it
 * takes any type.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ConcatExpressionRenderer extends BaseConcatExpressionRenderer
{
    /**
     * Join the rendered parts with `||`, the first cast to `TEXT`.
     *
     * @param non-empty-list<string> $parts
     */
    protected function renderConcat(array $parts): string
    {
        $parts[0] = 'CAST(' . $parts[0] . ' AS TEXT)';

        return parent::renderConcat($parts);
    }
}
