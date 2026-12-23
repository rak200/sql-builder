<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer as BaseIndexRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * PostgreSQL index renderer.
 *
 * PostgreSQL keeps an index in its table's schema. CREATE INDEX takes the schema on the table, and
 * rejects one before the index's name. DROP INDEX names no table, and finds an index by a qualified
 * name or along the search path, where an index of the same name in another schema can be found
 * first. So DROP INDEX writes the table's schema before the index's name.
 *
 * PostgreSQL takes every part of an index as the base renders it. Which of them a method takes is the
 * method's to say, and PostgreSQL says it as it creates the index: only a B-tree is unique or sorts
 * its keys, and a hash index takes one key and no `INCLUDE`. It builds an index `CONCURRENTLY` only
 * outside a transaction, and drops one that way only without `CASCADE`, which this refuses.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class IndexRenderer extends BaseIndexRenderer
{
    /**
     * Refuse the index as part of its table: PostgreSQL creates an index only with a statement of its own.
     *
     * @throws UnsupportedFeatureException always
     */
    public function renderDefinition(Index $component, Table $table): string
    {
        throw new UnsupportedFeatureException(
            "PostgreSQL has no index inside CREATE or ALTER TABLE; toStatements() gives {$component->name} a CREATE INDEX of its own."
        );
    }

    /**
     * DROP INDEX, refusing `CONCURRENTLY` with `CASCADE`, which PostgreSQL has no form of.
     *
     * @throws UnsupportedFeatureException if the index drops concurrently and with CASCADE
     */
    protected function renderDrop(Index $component): string
    {
        if ($component->concurrently && $component->cascade) {
            throw new UnsupportedFeatureException('PostgreSQL drops an index concurrently only without CASCADE.');
        }

        return parent::renderDrop($component);
    }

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
