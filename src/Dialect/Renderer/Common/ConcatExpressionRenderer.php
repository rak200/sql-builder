<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Concat as ConcatExpression;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see ConcatExpression} as `(a || b)`, the standard operator.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ConcatExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the parts joined, and the alias where the expression is projected. */
    public function render(ConcatExpression $component): string
    {
        $sql = $this->renderConcat($this->renderParts($component));

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /**
     * Join the rendered parts with `||`.
     *
     * @param non-empty-list<string> $parts
     */
    protected function renderConcat(array $parts): string
    {
        return '(' . implode(' || ', $parts) . ')';
    }

    /**
     * Each part, rendered in order.
     *
     * @return non-empty-list<string>
     */
    private function renderParts(ConcatExpression $component): array
    {
        return array_map(fn (ExpressionInterface $part): string => $this->dialect->renderExpression($part), $component->parts);
    }
}
