<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\JsonText as JsonTextExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see JsonTextExpression} as PostgreSQL reads it: the chain of {@see JsonExpressionRenderer}
 * with `->>` for its last step, `(CAST(doc AS JSONB) -> 'address' ->> 'city')`, and `#>> '{}'` for the
 * document itself.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonTextExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the value as text, and the alias where the expression is projected. */
    public function render(JsonTextExpression $component): string
    {
        $sql = $this->renderText($component);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** `(CAST(doc AS JSONB) -> 'a' ->> 'b')`, or `(CAST(doc AS JSONB) #>> '{}')` for the document. */
    protected function renderText(JsonTextExpression $component): string
    {
        $document = 'CAST(' . $this->dialect->renderExpression($component->json->document) . ' AS JSONB)';
        $steps = array_map(
            fn (int|string $step): string => is_int($step) ? (string) $step : $this->dialect->quoteValue($step),
            $component->json->path
        );
        $last = array_pop($steps);

        if ($last === null) {
            return "({$document} #>> '{}')";
        }

        return '(' . $document . implode('', array_map(static fn (string $step): string => " -> {$step}", $steps)) . " ->> {$last})";
    }
}
