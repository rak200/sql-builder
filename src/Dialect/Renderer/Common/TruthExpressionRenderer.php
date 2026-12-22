<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Truth as TruthExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see TruthExpression}, with optional alias.
 *
 * It writes `(1 = 1)` or `(1 = 0)`, as an `IN` or a `NOT IN` over an empty list renders, so that a
 * condition with nothing in it reads the same whichever way it was built.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class TruthExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the condition that holds for every row as `(1 = 1)`, and the one that holds for none as `(1 = 0)`. */
    public function render(TruthExpression $component): string
    {
        $sql = $component->holds ? '(1 = 1)' : '(1 = 0)';

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
