<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\JsonLength as JsonLengthExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see JsonLengthExpression} as PostgreSQL counts an array,
 * `CASE WHEN jsonb_typeof(x) = 'array' THEN jsonb_array_length(x) END`, testing the type first because
 * `jsonb_array_length()` raises an error on anything else.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JsonLengthExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the count, and the alias where the expression is projected. */
    public function render(JsonLengthExpression $component): string
    {
        $sql = $this->renderLength($component);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /**
     * `CASE WHEN jsonb_typeof(x) = 'array' THEN jsonb_array_length(x) END`, rendering the JSON once for
     * each place it is written, so that a value in it binds once for each placeholder.
     */
    protected function renderLength(JsonLengthExpression $component): string
    {
        return sprintf(
            "CASE WHEN jsonb_typeof(%s) = 'array' THEN jsonb_array_length(%s) END",
            $this->dialect->renderExpression($component->json),
            $this->dialect->renderExpression($component->json)
        );
    }
}
