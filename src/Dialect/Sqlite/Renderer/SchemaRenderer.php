<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SchemaRenderer as BaseSchemaRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite schema renderer, which always refuses.
 *
 * A schema in SQLite is an attached database: `ATTACH DATABASE` opens a file under a name, and
 * nothing creates, alters or drops one. A `schema.table` name still reaches a table of it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SchemaRenderer extends BaseSchemaRenderer
{
    /** Refuse the statement, which SQLite does not implement. */
    public function render(Schema $component): string
    {
        throw new UnsupportedFeatureException('SQLite has no CREATE, ALTER or DROP SCHEMA; a schema there is a database opened with ATTACH DATABASE.');
    }
}
