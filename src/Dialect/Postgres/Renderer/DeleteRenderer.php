<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer as BaseDeleteRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;

/**
 * PostgreSQL DELETE renderer.
 *
 * Refuses `ORDER BY` and `LIMIT`, which are MySQL extensions: PostgreSQL's DELETE has neither
 * clause, and 17 rejects `LIMIT` there as a syntax error. Rows are narrowed with `WHERE`
 * instead, for instance on the keys a subquery selects with its own `ORDER BY` and `LIMIT`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DeleteRenderer extends BaseDeleteRenderer
{
    /** Render a DELETE, refusing ORDER BY and LIMIT. */
    public function render(Delete $component): string
    {
        if ($component->orderBy !== [] || $component->limit !== null) {
            throw new UnsupportedFeatureException('PostgreSQL does not support ORDER BY or LIMIT on DELETE.');
        }

        return parent::render($component);
    }
}
