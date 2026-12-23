<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expression\JsonContains as JsonContainsExpression;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonContainsExpressionRenderer as BaseJsonContainsExpressionRenderer;

/**
 * Renders a {@see JsonContainsExpression} as a search with `json_each()`, which SQLite has where it
 * has no containment operator:
 * `CASE WHEN json_type(x) IS NULL THEN NULL ELSE EXISTS (SELECT 1 FROM json_each(x) WHERE …) END`.
 *
 * `json_each()` walks an array's elements, keyed by an integer, and gives a scalar as its one row,
 * with no key; an object's members, keyed by text, are left out, as PostgreSQL's `@>` leaves them
 * out of a scalar's search. Each row's type is tested with its value, so the string `'1'` is not the
 * number 1. The value a number is compared with is cast, as `json_each()` gives its value no type
 * affinity and PDO binds every value of `execute()` as text.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonContainsExpressionRenderer extends BaseJsonContainsExpressionRenderer
{
    /**
     * `CASE WHEN json_type(x) IS NULL THEN NULL ELSE EXISTS (SELECT 1 FROM json_each(x) WHERE …) END`,
     * rendering the JSON once for each place it is written and each part in the order it is written,
     * so that the values bind in the order of their placeholders.
     */
    protected function renderContains(JsonContainsExpression $component): string
    {
        $exists = 'CASE WHEN json_type(' . $this->dialect->renderExpression($component->json) . ') IS NULL THEN NULL ELSE EXISTS (SELECT 1 FROM json_each('
            . $this->dialect->renderExpression($component->json) . ') WHERE typeof(' . $this->dialect->quoteIdentifier('key') . ") <> 'text' AND ";
        $type = $this->dialect->quoteIdentifier('type');
        $value = $this->dialect->quoteIdentifier('value');
        $bound = fn (): string => $this->dialect->renderExpression(new Value($component->value));
        $match = match (true) {
            is_string($component->value) => "{$type} = 'text' AND {$value} = " . $bound(),
            is_int($component->value) => "{$type} IN ('integer', 'real') AND {$value} = CAST(" . $bound() . ' AS INTEGER)',
            is_float($component->value) => "{$type} IN ('integer', 'real') AND {$value} = CAST(" . $bound() . ' AS REAL)',
            default => "{$type} = '" . json_encode($component->value) . "'",
        };

        return $exists . $match . ') END';
    }
}
