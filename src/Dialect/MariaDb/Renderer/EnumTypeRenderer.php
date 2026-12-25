<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\EnumTypeRenderer as BaseEnumTypeRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB enumerated type renderer, which always refuses.
 *
 * MariaDB has no type apart from a column: each `ENUM` holds its own values.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class EnumTypeRenderer extends BaseEnumTypeRenderer
{
    /** Refuse the statement, which MariaDB does not implement. */
    public function render(EnumType $component): string
    {
        throw new UnsupportedFeatureException("MariaDB has no CREATE TYPE; an ENUM column holds its own values, from values(), and needs no {$component->name}.");
    }
}
