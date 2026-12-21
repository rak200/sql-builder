<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Excluded as ExcludedExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders an {@see ExcludedExpression} as `EXCLUDED.column`, the row an `ON CONFLICT` kept out, as
 * PostgreSQL and SQLite name it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ExcludedExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a column of the row the conflict kept out. */
    public function render(ExcludedExpression $component): string
    {
        return 'EXCLUDED.' . $this->dialect->quoteSingleIdentifier($component->column);
    }
}
