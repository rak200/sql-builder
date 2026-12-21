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
 * grouped in the outer query, is the form PostgreSQL runs. PostgreSQL rejects a lock beside
 * DISTINCT ON too; there the form it runs locks the rows whose keys a DISTINCT ON subquery selects,
 * so the lock holds only the rows kept.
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
    /** Render the locking clause, refusing it beside GROUP BY, HAVING, DISTINCT or DISTINCT ON. */
    protected function renderLock(Select $component): string
    {
        $beside = match (true) {
            $component->lock === null => null,
            !$component->groupBy->isEmpty() => 'GROUP BY',
            $component->having !== null => 'HAVING',
            !$component->distinctOn->isEmpty() => 'DISTINCT ON',
            $component->distinct => 'DISTINCT',
            default => null,
        };

        if ($beside === 'DISTINCT ON') {
            throw new UnsupportedFeatureException('PostgreSQL does not support a lock on a query with DISTINCT ON; select the key of each row it keeps in a subquery, and lock the rows with those keys in the outer query.');
        }

        if ($beside !== null) {
            throw new UnsupportedFeatureException("PostgreSQL does not support a lock on a query with {$beside}, whose rows are not rows of a table; lock the rows in a derived table, and apply the {$beside} in the outer query.");
        }

        return parent::renderLock($component);
    }
}
