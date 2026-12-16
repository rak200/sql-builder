<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer as BaseIndexRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite index renderer.
 *
 * Moves the schema of a qualified table to the index: an index belongs to the database its table is
 * in, and SQLite takes that name before the index and rejects it before the table. Refuses `CASCADE`
 * on DROP INDEX, which SQLite has no form of.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class IndexRenderer extends BaseIndexRenderer
{
    /** Render DROP INDEX, refusing CASCADE. */
    protected function renderDrop(Index $component): string
    {
        if ($component->cascade) {
            throw new UnsupportedFeatureException('SQLite DROP INDEX does not support CASCADE.');
        }

        return parent::renderDrop($component);
    }

    /** The index's name, after the database its table is in, where SQLite takes that name. */
    protected function renderName(Index $component): string
    {
        $name = parent::renderName($component);
        $dot = strrpos($component->table, '.');

        return $dot === false ? $name : $this->dialect->quoteIdentifier(substr($component->table, 0, $dot)) . '.' . $name;
    }

    /** The index's table without its database, which SQLite rejects there and reads from the index's name. */
    protected function renderTable(Index $component): string
    {
        $dot = strrpos($component->table, '.');
        $table = $dot === false ? $component->table : substr($component->table, $dot + 1);

        return $this->dialect->quoteIdentifier($this->dialect->resolveTableName($table));
    }
}
