<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Enum\CastType;
use Rak200\SqlBuilder\Common\Expression\Cast as CastExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\CastExpressionRenderer as BaseCastExpressionRenderer;

/**
 * Renders a {@see CastExpression} as SQLite converts: `CAST(x AS INTEGER)`, `REAL` and `TEXT`, and a
 * date or a time with `DATE()`, `DATETIME()` and `TIME()`.
 *
 * SQLite has no date types and reads a cast to any other name by its affinity, so
 * `CAST('2024-01-15' AS DATE)` is the number 2024; its date functions give the text it stores a date
 * as.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class CastExpressionRenderer extends BaseCastExpressionRenderer
{
    /** `CAST(x AS type)`, or a date function for a date or a time. */
    protected function renderCast(CastExpression $component): string
    {
        $function = match ($component->type) {
            CastType::Date => 'DATE',
            CastType::DateTime => 'DATETIME',
            CastType::Time => 'TIME',
            default => null,
        };

        if ($function === null) {
            return parent::renderCast($component);
        }

        return $function . '(' . $this->dialect->renderExpression($component->expression) . ')';
    }

    /** The name of a type in SQLite's terms. */
    protected function typeName(CastType $type): string
    {
        return match ($type) {
            CastType::Integer => 'INTEGER',
            CastType::Double => 'REAL',
            default => parent::typeName($type),
        };
    }
}
