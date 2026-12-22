<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer as BaseDeleteRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\Utils\Str;

/**
 * MariaDB DELETE renderer.
 *
 * A DELETE that reads other tables, through `Delete::using()`, renders as MariaDB's multi-table
 * DELETE, which names the table it deletes from before `FROM` and lists every table after it:
 * `DELETE x FROM t AS x, s WHERE …`. That form takes an alias in every version, takes `ORDER BY`
 * and `LIMIT` from 11.8, the version that brought them, and takes no `RETURNING`, which MariaDB has
 * on no multi-table DELETE.
 *
 * A DELETE of one table reads from the dialect's version what MariaDB added later: `RETURNING`,
 * from 10.0.5, and an alias on the table, from 11.6. Each is refused for an earlier version or none.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DeleteRenderer extends BaseDeleteRenderer
{
    /** Render a DELETE, as MariaDB's multi-table form where it reads other tables. */
    public function render(Delete $component): string
    {
        $table = $component->table;

        // A table the statement lacks is the parent's to refuse.
        if ($table === null) {
            return parent::render($component);
        }

        if ($component->using === []) {
            if ($table->alias !== null && !$this->dialect->supports(Feature::DeleteAlias)) {
                throw UnsupportedFeatureException::forVersion($this->dialect, Feature::DeleteAlias, 'MariaDB', 'an alias on DELETE');
            }

            return parent::render($component);
        }

        if (($component->orderBy !== [] || $component->limit !== null) && !$this->dialect->supports(Feature::DeleteUsingOrderByLimit)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::DeleteUsingOrderByLimit, 'MariaDB', 'ORDER BY and LIMIT on a multi-table DELETE');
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

    protected function renderReturning(Delete $component): string
    {
        if ($component->returning !== [] && !$this->dialect->supports(Feature::DeleteReturning)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::DeleteReturning, 'MariaDB', 'RETURNING on DELETE');
        }

        return parent::renderReturning($component);
    }
}
