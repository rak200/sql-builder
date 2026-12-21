<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer as BaseSetRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * PostgreSQL set operation renderer.
 *
 * Refuses an operand that locks its rows, as PostgreSQL rejects a lock in a UNION, INTERSECT or
 * EXCEPT. A derived table inside the operand that takes the lock is the form PostgreSQL runs.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SetRenderer extends BaseSetRenderer
{
    /** One operand in parentheses, refused when it locks its rows. */
    protected function renderOperand(Select $query): string
    {
        if ($query->lock !== null) {
            throw new UnsupportedFeatureException('PostgreSQL does not support a lock on an operand of UNION, INTERSECT or EXCEPT; lock the rows in a derived table inside the operand.');
        }

        return parent::renderOperand($query);
    }
}
