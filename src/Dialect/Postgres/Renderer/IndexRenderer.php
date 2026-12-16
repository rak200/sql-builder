<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer as BaseIndexRenderer;

/**
 * PostgreSQL index renderer.
 *
 * PostgreSQL keeps an index in its table's schema. CREATE INDEX takes the schema on the table, and
 * rejects one before the index's name. DROP INDEX names no table, and finds an index by a qualified
 * name or along the search path, where an index of the same name in another schema can be found
 * first. So DROP INDEX writes the table's schema before the index's name.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class IndexRenderer extends BaseIndexRenderer
{
    /** The index's name, after its table's schema on DROP INDEX, which names no table to find it in. */
    protected function renderName(Index $component): string
    {
        $name = parent::renderName($component);
        $dot = strrpos($component->table, '.');

        if ($component->mode !== Index::MODE_DROP || $dot === false) {
            return $name;
        }

        return $this->dialect->quoteIdentifier(substr($component->table, 0, $dot)) . '.' . $name;
    }
}
