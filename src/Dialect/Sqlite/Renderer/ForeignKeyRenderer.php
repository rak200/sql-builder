<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ForeignKeyRenderer as BaseForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite foreign key renderer.
 *
 * Refuses a qualified parent table: a foreign key there stays inside one database, so SQLite takes
 * the parent's name alone.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ForeignKeyRenderer extends BaseForeignKeyRenderer
{
    /** Render a FOREIGN KEY constraint, refusing a parent table with a schema. */
    public function render(ForeignKey $component): string
    {
        if (Name::isQualified($component->referenceTable)) {
            throw new UnsupportedFeatureException("SQLite keeps a foreign key inside one database; name {$component->referenceTable} without the schema, or write \\. for a dot that is part of the name.");
        }

        return parent::render($component);
    }
}
