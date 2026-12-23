<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer as BaseColumnRenderer;

/**
 * MariaDB / MySQL column renderer.
 *
 * Remaps the logical {@see DataType::Uuid} to the physical `BINARY(16)`
 * storage type, which every MariaDB and MySQL has; MariaDB's native `UUID`
 * type arrived only in 10.7. The simulation stores UUIDs as 16-byte binary
 * values, converted with `UNHEX()` and `HEX()` at the value and projection
 * boundaries.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ColumnRenderer extends BaseColumnRenderer
{
    /** The column's type, `BINARY(16)` for a UUID, whose size is checked all the same and then dropped. */
    protected function renderType(Column $component): string
    {
        $type = parent::renderType($component);

        return $component->type === DataType::Uuid ? 'BINARY(16)' : $type;
    }
}
