<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Extract as ExtractExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders an {@see ExtractExpression} as the standard `EXTRACT(part FROM x)`, which MariaDB takes.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ExtractExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the part read, and the alias where the expression is projected. */
    public function render(ExtractExpression $component): string
    {
        $sql = $this->renderExtract($component);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** `EXTRACT(part FROM x)`. */
    protected function renderExtract(ExtractExpression $component): string
    {
        return 'EXTRACT(' . $component->part->value . ' FROM ' . $this->dialect->renderExpression($component->expression) . ')';
    }
}
