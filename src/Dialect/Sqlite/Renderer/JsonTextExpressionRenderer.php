<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expression\JsonText as JsonTextExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonTextExpressionRenderer as BaseJsonTextExpressionRenderer;

/**
 * Renders a {@see JsonTextExpression} as
 * `CASE json_type(x) WHEN 'text' THEN x ->> '$' WHEN 'null' THEN NULL ELSE x END`, over the JSON that
 * {@see JsonExpressionRenderer} extracts.
 *
 * `->>` alone gives SQLite's own values: `true` as 1, 1.50 as the number 1.5, and a number too large
 * for an integer as a float that has lost digits. So only a string is read with it, and any other
 * value is the JSON text `->` gives, which keeps a number as the document writes it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonTextExpressionRenderer extends BaseJsonTextExpressionRenderer
{
    /**
     * `CASE json_type(x) WHEN 'text' THEN x ->> '$' WHEN 'null' THEN NULL ELSE x END`, rendering the
     * JSON once for each place it is written.
     */
    protected function renderText(JsonTextExpression $component): string
    {
        return sprintf(
            "CASE json_type(%s) WHEN 'text' THEN %s ->> '$' WHEN 'null' THEN NULL ELSE %s END",
            $this->dialect->renderExpression($component->json),
            $this->dialect->renderExpression($component->json),
            $this->dialect->renderExpression($component->json)
        );
    }
}
