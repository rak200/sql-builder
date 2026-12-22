<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expression\JsonLength as JsonLengthExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonLengthExpressionRenderer as BaseJsonLengthExpressionRenderer;

/**
 * Renders a {@see JsonLengthExpression} as
 * `CASE WHEN json_type(x) = 'array' THEN json_array_length(x) END`, testing the type first because
 * `json_array_length()` gives 0 for anything else.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonLengthExpressionRenderer extends BaseJsonLengthExpressionRenderer
{
    /** `CASE WHEN json_type(x) = 'array' THEN json_array_length(x) END`, rendering the JSON once for each place it is written. */
    protected function renderLength(JsonLengthExpression $component): string
    {
        return sprintf(
            "CASE WHEN json_type(%s) = 'array' THEN json_array_length(%s) END",
            $this->dialect->renderExpression($component->json),
            $this->dialect->renderExpression($component->json)
        );
    }
}
