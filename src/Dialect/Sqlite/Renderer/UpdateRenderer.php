<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\UpdateRenderer as BaseUpdateRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Update;

/**
 * SQLite UPDATE renderer.
 *
 * Refuses `ORDER BY` and `LIMIT`, which SQLite parses only where it was compiled with
 * `SQLITE_ENABLE_UPDATE_DELETE_LIMIT`, off by default: Debian's build has it and Alpine's does not.
 * Rows are narrowed with `WHERE` instead, for instance on the keys a subquery selects with its own
 * `ORDER BY` and `LIMIT`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UpdateRenderer extends BaseUpdateRenderer
{
    /** Render an UPDATE, refusing ORDER BY and LIMIT. */
    public function render(Update $component): string
    {
        if ($component->orderBy !== [] || $component->limit !== null) {
            throw new UnsupportedFeatureException('SQLite does not support ORDER BY or LIMIT on UPDATE, except in a build that enables them.');
        }

        return parent::render($component);
    }
}
