<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\UpdateRenderer as BaseUpdateRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Update;

/**
 * PostgreSQL UPDATE renderer.
 *
 * Refuses `ORDER BY` and `LIMIT`, which are MySQL extensions: PostgreSQL's UPDATE has neither
 * clause, and 17 rejects `LIMIT` there as a syntax error. Rows are narrowed with `WHERE`
 * instead, for instance on the keys a subquery selects with its own `ORDER BY` and `LIMIT`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UpdateRenderer extends BaseUpdateRenderer
{
    /** Render an UPDATE, refusing ORDER BY and LIMIT. */
    public function render(Update $component): string
    {
        if ($component->orderBy !== [] || $component->limit !== null) {
            throw new UnsupportedFeatureException('PostgreSQL does not support ORDER BY or LIMIT on UPDATE.');
        }

        return parent::render($component);
    }
}
