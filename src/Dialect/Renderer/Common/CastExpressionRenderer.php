<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Enum\CastType;
use Rak200\SqlBuilder\Common\Expression\Cast as CastExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see CastExpression} as `CAST(x AS type)`, with the standard's names for the types,
 * which are PostgreSQL's.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class CastExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render the conversion, and the alias where the expression is projected. */
    public function render(CastExpression $component): string
    {
        $sql = $this->renderCast($component);

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** `CAST(x AS type)`. */
    protected function renderCast(CastExpression $component): string
    {
        return 'CAST(' . $this->dialect->renderExpression($component->expression) . ' AS ' . $this->typeName($component->type) . ')';
    }

    /** The name of a type in the standard's terms. */
    protected function typeName(CastType $type): string
    {
        return match ($type) {
            CastType::Integer => 'BIGINT',
            CastType::Double => 'DOUBLE PRECISION',
            CastType::Text => 'TEXT',
            CastType::Date => 'DATE',
            CastType::DateTime => 'TIMESTAMP',
            CastType::Time => 'TIME',
        };
    }
}
