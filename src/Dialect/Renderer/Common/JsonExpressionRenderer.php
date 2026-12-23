<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Json as JsonExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see JsonExpression} as PostgreSQL reads it: the document cast to `jsonb`, then `->` for
 * each step, `(CAST(doc AS JSONB) -> 'address' -> 0)`.
 *
 * The cast lets one form serve a `json` column, a `jsonb` one and text alike, and gives `@>`, which
 * only `jsonb` has, the type it needs; on a `jsonb` column it is no cast at all. The parentheses
 * keep the chain whole where it meets another operator, as `||` and `->` share a precedence and
 * would otherwise take their operands in the order written.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the JSON at the path, and the alias where the expression is projected. */
    public function render(JsonExpression $component): string
    {
        $sql = $this->renderJson($component);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** `(CAST(doc AS JSONB) -> 'key' -> 0)`, or the cast document alone where the path is empty. */
    protected function renderJson(JsonExpression $component): string
    {
        $document = 'CAST(' . $this->dialect->renderExpression($component->document) . ' AS JSONB)';

        if ($component->path === []) {
            return $document;
        }

        return '(' . $document . implode('', array_map(fn (int|string $step): string => ' -> ' . $this->renderStep($step), $component->path)) . ')';
    }

    /** A key as a quoted string, and an index as a number, which `->` reads apart. */
    private function renderStep(int|string $step): string
    {
        return is_int($step) ? (string) $step : $this->dialect->quoteValue($step);
    }
}
