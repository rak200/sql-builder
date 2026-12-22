<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer as BaseDeleteRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;

/**
 * SQLite DELETE renderer.
 *
 * SQLite has no `USING` on DELETE, so the tables `Delete::using()` gives move into a subquery that
 * holds the statement's WHERE: `DELETE FROM t AS x WHERE EXISTS (SELECT 1 FROM s WHERE …)`. A row
 * of the target goes where some row of the other tables meets the condition, as under `USING`.
 *
 * Refuses `ORDER BY` and `LIMIT`, which SQLite parses only where it was compiled with
 * `SQLITE_ENABLE_UPDATE_DELETE_LIMIT`, as on UPDATE. The rows are narrowed with `WHERE` and a
 * subquery instead.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DeleteRenderer extends BaseDeleteRenderer
{
    /** Render a DELETE, refusing ORDER BY and LIMIT. */
    public function render(Delete $component): string
    {
        if ($component->orderBy !== [] || $component->limit !== null) {
            throw new UnsupportedFeatureException('SQLite does not support ORDER BY or LIMIT on DELETE, except in a build that enables them.');
        }

        return parent::render($component);
    }

    /** Nothing: SQLite has no `USING`, and {@see renderWhere()} reads its tables instead. */
    protected function renderUsing(Delete $component): string
    {
        return '';
    }

    /** The WHERE, inside an `EXISTS` over the tables of `Delete::using()` where there are some. */
    protected function renderWhere(Delete $component): string
    {
        if ($component->using === []) {
            return parent::renderWhere($component);
        }

        $tables = array_map(fn ($table) => $this->dialect->renderTableReference($table), $component->using);

        return ' WHERE EXISTS (SELECT 1 FROM ' . implode(', ', $tables) . parent::renderWhere($component) . ')';
    }
}
