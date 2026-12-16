<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer as BaseInsertRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Insert;

/**
 * SQLite INSERT renderer.
 *
 * Refuses `ON DUPLICATE KEY UPDATE`, MySQL's upsert, as SQLite's is `ON CONFLICT`.
 *
 * Gives a SELECT that an ON CONFLICT follows a `WHERE TRUE` when it has no WHERE of its own. SQLite
 * reads the ON right after a FROM as a join condition and rejects the rest, and a WHERE that is
 * always true is the way out its documentation gives.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class InsertRenderer extends BaseInsertRenderer
{
    /** The rows to insert, with a WHERE between a SELECT and the ON CONFLICT after it. */
    protected function renderSource(Insert $component): string
    {
        $select = $component->select;

        if ($select === null || $select->where !== null || $component->conflictColumns === null) {
            return parent::renderSource($component);
        }

        return $this->dialect->renderSelect((clone $select)->where(Expression::raw('TRUE')));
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
