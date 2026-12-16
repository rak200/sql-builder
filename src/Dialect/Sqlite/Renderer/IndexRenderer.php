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
 * An index already named with its table's schema keeps it. One named with another schema is refused:
 * SQLite would look for the table in the index's database, and index a table of the same name there.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class IndexRenderer extends BaseIndexRenderer
{
    /** Render CREATE INDEX, qualifying the index rather than the table. */
    protected function renderCreate(Index $component): string
    {
        return parent::renderCreate($this->qualify($component));
    }

    /** Render DROP INDEX, qualifying the index as CREATE does, and refusing CASCADE. */
    protected function renderDrop(Index $component): string
    {
        if ($component->cascade) {
            throw new UnsupportedFeatureException('SQLite DROP INDEX does not support CASCADE.');
        }

        return parent::renderDrop($this->qualify($component));
    }

    /** The index, with its table's schema moved to its own name. */
    private function qualify(Index $index): Index
    {
        $dot = strrpos($index->table, '.');

        if ($dot === false) {
            return $index;
        }

        $schema = substr($index->table, 0, $dot);
        $named = strrpos($index->name, '.');

        if ($named !== false && substr($index->name, 0, $named) !== $schema) {
            throw new UnsupportedFeatureException(
                "SQLite keeps an index in its table's database, so {$index->name} cannot index {$index->table}."
            );
        }

        return (clone $index)
            ->name($named === false ? $schema . '.' . $index->name : $index->name)
            ->table(substr($index->table, $dot + 1))
        ;
    }
}
