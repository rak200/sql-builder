<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer as BaseDeleteRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\Utils\Str;

/**
 * MariaDB DELETE renderer.
 *
 * A DELETE that reads other tables, through `Delete::using()`, renders as MariaDB's multi-table
 * DELETE, which names the table it deletes from before `FROM` and lists every table after it:
 * `DELETE x FROM t AS x, s WHERE …`. That form takes no `RETURNING`, so it is refused there.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DeleteRenderer extends BaseDeleteRenderer
{
    /** Render a DELETE, as MariaDB's multi-table form where it reads other tables. */
    public function render(Delete $component): string
    {
        $table = $component->table;

        // One table, or a statement the parent refuses for the table it lacks.
        if ($table === null || $component->using === []) {
            return parent::render($component);
        }

        if ($component->returning !== []) {
            throw new UnsupportedFeatureException('MariaDB does not support RETURNING on a multi-table DELETE.');
        }

        $tables = array_map(fn ($reference) => $this->dialect->renderTableReference($reference), [$table, ...$component->using]);
        // A table without an alias renders as its name alone, which is how the statement names it.
        $target = $table->alias === null ? $this->dialect->renderTableReference($table) : $this->dialect->quoteIdentifier($table->alias);

        return "DELETE {$target} FROM " . implode(', ', $tables)
            . $this->renderWhere($component)
            . $this->renderOrderBy($component)
            . Str::wrap((string) $component->limit, ' LIMIT ');
    }
}
