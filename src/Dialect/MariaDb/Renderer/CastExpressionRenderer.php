<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Enum\CastType;
use Rak200\SqlBuilder\Common\Expression\Cast as CastExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\CastExpressionRenderer as BaseCastExpressionRenderer;

/**
 * Renders a {@see CastExpression} with the names MariaDB's `CAST` takes, which rejects `BIGINT`,
 * `DOUBLE PRECISION`, `TEXT` and `TIMESTAMP` as syntax errors: `SIGNED`, `DOUBLE`, `CHAR` and
 * `DATETIME`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class CastExpressionRenderer extends BaseCastExpressionRenderer
{
    /** The name of a type in MariaDB's terms. */
    protected function typeName(CastType $type): string
    {
        return match ($type) {
            CastType::Integer => 'SIGNED',
            CastType::Double => 'DOUBLE',
            CastType::Text => 'CHAR',
            CastType::DateTime => 'DATETIME',
            default => parent::typeName($type),
        };
    }
}
