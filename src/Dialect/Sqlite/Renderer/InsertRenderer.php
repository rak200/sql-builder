<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer as BaseInsertRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * SQLite INSERT renderer.
 *
 * Refuses `ON DUPLICATE KEY UPDATE`, MySQL's upsert, as SQLite's is `ON CONFLICT`. Refuses as well
 * the two upserts SQLite's grammar has no place for: a constraint named as the conflict target, and
 * an upsert after `DEFAULT VALUES`, which SQLite 3.46 rejects as a syntax error.
 *
 * Gives a SELECT that an ON CONFLICT follows a `WHERE TRUE` when it has no WHERE of its own. SQLite
 * reads the ON right after a FROM as a join condition and rejects the rest, and a WHERE that is
 * always true is the way out its documentation gives. A set operation cannot take that WHERE, so it
 * is read from a derived table that does: `SELECT * FROM (…) WHERE TRUE`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class InsertRenderer extends BaseInsertRenderer
{
    /** The rows to insert, with a WHERE between a SELECT, or a set operation, and the ON CONFLICT after it. */
    protected function renderSource(Insert $component): string
    {
        $select = $component->select;

        if ($select instanceof Set && $component->conflictColumns !== null) {
            return 'SELECT * FROM (' . $this->dialect->renderSet($select) . ') WHERE TRUE';
        }

        if (!$select instanceof Select || $select->where !== null || $component->conflictColumns === null) {
            return parent::renderSource($component);
        }

        return $this->dialect->renderSelect((clone $select)->where(Expression::raw('TRUE')));
    }

    /** Render ON CONFLICT, refusing a constraint as the target and an upsert after DEFAULT VALUES. */
    protected function renderOnConflict(Insert $component): string
    {
        if ($component->conflictConstraint !== null) {
            throw new UnsupportedFeatureException('SQLite does not support ON CONFLICT ON CONSTRAINT; name the columns in onConflict().');
        }

        if ($component->defaultValues && $component->conflictColumns !== null) {
            throw new UnsupportedFeatureException('SQLite does not support an upsert after DEFAULT VALUES.');
        }

        return parent::renderOnConflict($component);
    }

    /** Refuse ON DUPLICATE KEY UPDATE. */
    protected function renderOnDuplicateKeyUpdate(Insert $component): string
    {
        if ($component->onDuplicateKey !== []) {
            throw new UnsupportedFeatureException('SQLite does not support ON DUPLICATE KEY UPDATE; use onConflict().');
        }

        return '';
    }
}
