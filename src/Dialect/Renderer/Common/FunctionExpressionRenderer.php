<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Func as FunctionExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see FunctionExpression} as `NAME(arg1, arg2, ...)`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class FunctionExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a function call. */
    public function render(FunctionExpression $component): string
    {
        $arguments = array_map(
            fn ($argument) => $this->dialect->renderExpression($argument),
            $component->arguments
        );

        $sql = sprintf('%s(%s)', $component->name, implode(', ', $arguments));

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
