<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\JsonText as JsonTextExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonTextExpressionRenderer as BaseJsonTextExpressionRenderer;

/**
 * Renders a {@see JsonTextExpression} as
 * `CASE JSON_TYPE(x) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(x) END`, over the JSON that
 * {@see JsonExpressionRenderer} extracts.
 *
 * `JSON_UNQUOTE()` alone gives a JSON `null` as the text `null`, and a `NULLIF()` on that text
 * would take the string `"null"` with it, as MariaDB compares extracted JSON as JSON. `JSON_VALUE()`
 * gives `true` as `1` and an object as NULL.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonTextExpressionRenderer extends BaseJsonTextExpressionRenderer
{
    /** `CASE JSON_TYPE(x) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(x) END`, rendering the JSON once for each place it is written. */
    protected function renderText(JsonTextExpression $component): string
    {
        return sprintf(
            "CASE JSON_TYPE(%s) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(%s) END",
            $this->dialect->renderExpression($component->json),
            $this->dialect->renderExpression($component->json)
        );
    }
}
