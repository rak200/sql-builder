<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer as BaseDeleteRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;

/**
 * SQLite DELETE renderer.
 *
 * Refuses `USING`, which SQLite has no form of, and `ORDER BY` and `LIMIT`, which it parses only
 * where it was compiled with `SQLITE_ENABLE_UPDATE_DELETE_LIMIT`, as on UPDATE. Either way the rows
 * are narrowed with `WHERE` and a subquery.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DeleteRenderer extends BaseDeleteRenderer
{
    /** Render a DELETE, refusing USING, ORDER BY and LIMIT. */
    public function render(Delete $component): string
    {
        if ($component->using !== []) {
            throw new UnsupportedFeatureException('SQLite does not support DELETE ... USING; use a subquery in WHERE.');
        }

        if ($component->orderBy !== [] || $component->limit !== null) {
            throw new UnsupportedFeatureException('SQLite does not support ORDER BY or LIMIT on DELETE, except in a build that enables them.');
        }

        return parent::render($component);
    }
}
