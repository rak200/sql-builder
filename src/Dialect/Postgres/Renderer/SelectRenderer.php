<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer as BaseSelectRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * PostgreSQL SELECT renderer.
 *
 * Refuses a lock on a query with GROUP BY, HAVING or DISTINCT, whose rows stand for groups of rows
 * of a table rather than rows of one, as PostgreSQL rejects it. A derived table that takes the lock,
 * grouped in the outer query, is the form PostgreSQL runs.
 *
 * The refusal reads the query's own clauses. PostgreSQL also rejects a lock beside an aggregate or
 * a window function, on the nullable side of an outer join, and over a derived table that groups or
 * is a set operation, and reports each itself: a function's name does not say whether it aggregates,
 * so no renderer can see all of them.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SelectRenderer extends BaseSelectRenderer
{
    /** Render the locking clause, refusing it beside GROUP BY, HAVING or DISTINCT. */
    protected function renderLock(Select $component): string
    {
        $beside = match (true) {
            $component->lock === null => null,
            !$component->groupBy->isEmpty() => 'GROUP BY',
            $component->having !== null => 'HAVING',
            $component->distinct => 'DISTINCT',
            default => null,
        };

        if ($beside !== null) {
            throw new UnsupportedFeatureException("PostgreSQL does not support a lock on a query with {$beside}, whose rows are not rows of a table; lock the rows in a derived table, and apply the {$beside} in the outer query.");
        }

        return parent::renderLock($component);
    }
}
