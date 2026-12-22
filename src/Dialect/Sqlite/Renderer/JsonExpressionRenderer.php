<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expression\Json as JsonExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonExpressionRenderer as BaseJsonExpressionRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * Renders a {@see JsonExpression} as `(doc -> '$."address"[0]')`, and the document itself where the
 * path is empty. `->` came in SQLite 3.38, before the oldest version the dialect renders for.
 *
 * A key that holds a double quote is refused, as SQLite 3.46 and earlier find no such key whatever
 * the path writes; 3.54 does. SQLite 3.40 also compares a key as the document spells it, so a key
 * the document writes with an escape, as PHP's `json_encode()` writes `é` and `/` by default, is
 * found from 3.46 and not on 3.40. An index on a value that is not an array finds nothing.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonExpressionRenderer extends BaseJsonExpressionRenderer
{
    /**
     * `(doc -> '$."key"[0]')`, or the document where the path is empty.
     *
     * @throws UnsupportedFeatureException for a key that holds a double quote
     */
    protected function renderJson(JsonExpression $component): string
    {
        $document = $this->dialect->renderExpression($component->document);

        foreach ($component->path as $step) {
            if (is_string($step) && str_contains($step, '"')) {
                throw new UnsupportedFeatureException('SQLite 3.46 and earlier find no JSON key that holds a double quote, so the SQLite dialect refuses one.');
            }
        }

        return $component->path === [] ? $document : '(' . $document . ' -> ' . $this->dialect->quoteValue($component->jsonPath()) . ')';
    }
}
