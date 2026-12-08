<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Value as ValueExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see ValueExpression} (literal value with optional alias).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ValueExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a literal, quoted. */
    public function render(ValueExpression $component): string
    {
        $sql = $this->dialect->binder !== null
            ? $this->dialect->binder->bind($component->value)
            : $this->dialect->quoteValue($component->value);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }
}
