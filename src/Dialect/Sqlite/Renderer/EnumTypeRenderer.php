<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\EnumTypeRenderer as BaseEnumTypeRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite enumerated type renderer, which always refuses.
 *
 * SQLite has no type of a user's own, and no `ENUM` in a column either.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class EnumTypeRenderer extends BaseEnumTypeRenderer
{
    /** Refuse the statement, which SQLite does not implement. */
    public function render(EnumType $component): string
    {
        throw new UnsupportedFeatureException("SQLite has no CREATE TYPE; make each column of {$component->name} a VARCHAR, and give its table a Check of the values.");
    }
}
