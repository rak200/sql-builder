<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\JsonContains as JsonContainsExpression;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonContainsExpressionRenderer as BaseJsonContainsExpressionRenderer;

/**
 * Renders a {@see JsonContainsExpression} as `JSON_CONTAINS(x, ?)`, with the scalar given as JSON
 * text. `JSON_CONTAINS()` also searches an array inside the array, which PostgreSQL's `@>` does not.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonContainsExpressionRenderer extends BaseJsonContainsExpressionRenderer
{
    /** `JSON_CONTAINS(x, ?)`. */
    protected function renderContains(JsonContainsExpression $component): string
    {
        return 'JSON_CONTAINS(' . $this->dialect->renderExpression($component->json) . ', '
            . $this->dialect->renderExpression(new Value($component->jsonValue())) . ')';
    }
}
