<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\JsonLength as JsonLengthExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonLengthExpressionRenderer as BaseJsonLengthExpressionRenderer;

/**
 * Renders a {@see JsonLengthExpression} as `CASE WHEN JSON_TYPE(x) = 'ARRAY' THEN JSON_LENGTH(x) END`,
 * testing the type first because `JSON_LENGTH()` also counts an object's members and gives 1 for a
 * scalar.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonLengthExpressionRenderer extends BaseJsonLengthExpressionRenderer
{
    /** `CASE WHEN JSON_TYPE(x) = 'ARRAY' THEN JSON_LENGTH(x) END`, rendering the JSON once for each place it is written. */
    protected function renderLength(JsonLengthExpression $component): string
    {
        return sprintf(
            "CASE WHEN JSON_TYPE(%s) = 'ARRAY' THEN JSON_LENGTH(%s) END",
            $this->dialect->renderExpression($component->json),
            $this->dialect->renderExpression($component->json)
        );
    }
}
