<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\UpdateRenderer as BaseUpdateRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Update;
use Rak200\Utils\Str;

/**
 * MariaDB UPDATE renderer.
 *
 * An UPDATE that reads other tables, through `Update::from()`, renders as MariaDB's multi-table
 * UPDATE, which lists every table after `UPDATE`: `UPDATE t AS x, s SET x.a = s.a WHERE …`. Each
 * column it sets is qualified with the target's alias, or its name where it has none, as MariaDB
 * finds a column that two of the tables share ambiguous; a column already qualified is written as
 * it is. That form takes `LIMIT`, which counts rows of the join, but no `RETURNING`, which MariaDB
 * has on no multi-table UPDATE, and no `ORDER BY`.
 *
 * MariaDB runs a sorted multi-table UPDATE, and where its sort goes through a temporary table it
 * sets each row from the last row the join read instead of the row it updates, with no error and
 * no warning (MDEV-41585, open). Sorting on a column of a table other than the target was enough
 * on every release measured, 10.4 to 13.1.
 *
 * An UPDATE of one table renders `RETURNING` from MariaDB 13.0, the version that brought it,
 * refusing it for an earlier version or none.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UpdateRenderer extends BaseUpdateRenderer
{
    /** Render an UPDATE, as MariaDB's multi-table form where it reads other tables. */
    public function render(Update $component): string
    {
        $table = $component->table;

        // One table, or a statement the parent refuses for what it lacks.
        if ($table === null || $component->from === [] || $component->assignments === []) {
            return parent::render($component);
        }

        if ($component->orderBy !== []) {
            throw new UnsupportedFeatureException('MariaDB can take the values of a sorted multi-table UPDATE from the wrong rows of the join (MDEV-41585), so ORDER BY is refused beside from(); sort an UPDATE of one table that reads the others in a subquery.');
        }

        if ($component->returning !== []) {
            throw new UnsupportedFeatureException('MariaDB does not support RETURNING on a multi-table UPDATE.');
        }

        $tables = array_map(fn ($reference) => $this->dialect->renderTableReference($reference), [$table, ...$component->from]);
        // A table without an alias renders as its name alone, which is what qualifies its columns.
        $target = $table->alias === null ? $this->dialect->renderTableReference($table) : $this->dialect->quoteIdentifier($table->alias);
        $assignments = [];

        foreach ($component->assignments as $column => $value) {
            $name = $this->dialect->quoteIdentifier($column);
            $assignments[] = (Name::isQualified($column) ? $name : "{$target}.{$name}") . ' = ' . $this->dialect->renderExpression($value);
        }

        return 'UPDATE ' . implode(', ', $tables) . ' SET ' . implode(', ', $assignments)
            . $this->renderWhere($component)
            . Str::wrap((string) $component->limit, ' LIMIT ');
    }

    protected function renderReturning(Update $component): string
    {
        if ($component->returning !== [] && !$this->dialect->supports(Feature::UpdateReturning)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::UpdateReturning, 'MariaDB', 'RETURNING on UPDATE');
        }

        return parent::renderReturning($component);
    }
}
