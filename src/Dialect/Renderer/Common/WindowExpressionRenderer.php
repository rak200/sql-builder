<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Window as WindowExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see WindowExpression} as `<function> OVER <window>[ AS alias]`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class WindowExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a function evaluated over a window. */
    public function render(WindowExpression $component): string
    {
        $sql = sprintf(
            '%s OVER %s',
            $this->dialect->renderExpression($component->function),
            $this->dialect->renderWindow($component->window)
        );

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
