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
    protected function renderType(Column $component): string
    {
        if ($component->type === DataType::Uuid) {
            return 'BINARY(16)';
        }

        return parent::renderType($component);
    }
}
