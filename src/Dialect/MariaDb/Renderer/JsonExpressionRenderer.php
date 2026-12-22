<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Expression\Json as JsonExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonExpressionRenderer as BaseJsonExpressionRenderer;

/**
 * Renders a {@see JsonExpression} as `JSON_EXTRACT(doc, '$."address"[0]')`, and the document itself
 * where the path is empty.
 *
 * `JSON_EXTRACT()` compares a key as the document spells it, so a key the document writes with an
 * escape is not found: PHP's `json_encode()` writes `é` as `\u00e9` and `/` as `\/` by default,
 * where `JSON_UNESCAPED_UNICODE` and `JSON_UNESCAPED_SLASHES` leave them as they are. An index on a
 * value that is not an array reads the value itself as its only element.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonExpressionRenderer extends BaseJsonExpressionRenderer
{
    /** `JSON_EXTRACT(doc, '$."key"[0]')`, or the document where the path is empty. */
    protected function renderJson(JsonExpression $component): string
    {
        $document = $this->dialect->renderExpression($component->document);

        return $component->path === [] ? $document : 'JSON_EXTRACT(' . $document . ', ' . $this->dialect->quoteValue($component->jsonPath()) . ')';
    }
}
