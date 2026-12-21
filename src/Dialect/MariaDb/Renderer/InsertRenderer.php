<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer as BaseInsertRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Insert;

/**
 * MariaDB INSERT renderer.
 *
 * - Permits the inherited `ON DUPLICATE KEY UPDATE` clause and translates
 *   `onConflict()->doUpdate(...)` to it (so portable upsert code works).
 * - Translates `doNothing()` to an `ON DUPLICATE KEY UPDATE` that sets one column to itself,
 *   which leaves the existing row as it was. `INSERT IGNORE` would do it too, but it also turns
 *   other errors, such as a truncated value or a missing foreign key, into warnings.
 * - Writes `DEFAULT VALUES`, which MariaDB has no form of, as `() VALUES ()`.
 * - Rejects `onConflictWhere()` and `onConflictConstraint()` because
 *   MariaDB / MySQL have no direct equivalent.
 * - Renders `RETURNING` from MariaDB 10.5, the version that brought it, and
 *   refuses it for an earlier version or none.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class InsertRenderer extends BaseInsertRenderer
{
    /** The rows to insert, a row of defaults written `() VALUES ()`. */
    protected function renderSource(Insert $component): string
    {
        return $component->defaultValues ? '() VALUES ()' : parent::renderSource($component);
    }

    protected function renderOnConflict(Insert $component): string
    {
        if ($component->conflictColumns === null) {
            return '';
        }

        if ($component->conflictConstraint !== null) {
            throw new UnsupportedFeatureException(
                'MariaDB / MySQL do not support a constraint as the conflict target; ON DUPLICATE KEY UPDATE covers every unique key, so use onConflict().'
            );
        }
        if ($component->conflictWhere !== null) {
            throw new UnsupportedFeatureException(
                'MariaDB / MySQL do not support a WHERE clause on conflict resolution.'
            );
        }
        if ($component->conflictDoNothing) {
            return ' ON DUPLICATE KEY UPDATE ' . $this->renderNoChange($component);
        }

        $assignments = [];
        foreach ($component->conflictUpdates ?? [] as $column => $value) {
            $assignments[] = sprintf(
                '%s = %s',
                $this->dialect->quoteIdentifier($column),
                $this->dialect->renderExpression($value)
            );
        }

        return ' ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
    }

    protected function renderReturning(Insert $component): string
    {
        if ($component->returning !== [] && !$this->dialect->supports(Feature::InsertReturning)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::InsertReturning, 'MariaDB', 'RETURNING on INSERT');
        }

        return parent::renderReturning($component);
    }

    /**
     * The assignment that leaves a duplicate row as it was: the first conflict column, else the
     * first inserted one, set to itself. The column is qualified with the table, because after an
     * `INSERT … SELECT` whose source has a column of that name, MariaDB rejects the bare name as
     * ambiguous.
     *
     * @throws UnsupportedFeatureException when the statement names neither
     */
    private function renderNoChange(Insert $component): string
    {
        $column = $component->conflictColumns[0] ?? $component->columns[0] ?? throw new UnsupportedFeatureException(
            'MariaDB / MySQL have no DO NOTHING, and set a column to itself instead; name the conflict columns in onConflict() or the inserted ones in columns().'
        );
        $reference = $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->table))
            . '.' . $this->dialect->quoteIdentifier($column);

        return $reference . ' = ' . $reference;
    }
}
