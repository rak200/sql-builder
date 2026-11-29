<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer as BaseTableRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * PostgreSQL table renderer.
 *
 * Refuses an index inside `CREATE TABLE` or `ALTER TABLE`: PostgreSQL has no index definition in
 * either statement, and creates an index only with a `CREATE INDEX` of its own. Build that with
 * {@see Index::create()} and render it after the table.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class TableRenderer extends BaseTableRenderer
{
    /**
     * Refuse the index, which PostgreSQL creates only with a statement of its own.
     *
     * @throws UnsupportedFeatureException always
     */
    protected function renderIndexDefinition(Table $table, Index $index): string
    {
        throw new UnsupportedFeatureException(
            "PostgreSQL has no index inside CREATE or ALTER TABLE; create {$index->name} with Index::create() instead."
        );
    }
}
