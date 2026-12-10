<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Enum\JoinType;
use Rak200\SqlBuilder\Common\Join;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JoinRenderer as BaseJoinRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB JOIN renderer.
 *
 * Refuses a `LATERAL` join and a `FULL` join, which MariaDB has no form of. A lateral derived table
 * is a syntax error on 11.8 and 13.1. A full outer join fails worse: MariaDB parses `FULL` as an
 * alias for the table before it and runs what is left as an inner join, so
 * `a FULL JOIN b USING (id)` returns the inner join's rows without an error (MDEV-31623, closed as
 * not a bug). Rendering either would move the failure to the server, or hide it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JoinRenderer extends BaseJoinRenderer
{
    /** Render a JOIN clause, refusing a LATERAL or FULL one. */
    public function render(Join $component): string
    {
        if ($component->lateral) {
            throw new UnsupportedFeatureException('MariaDB does not support LATERAL joins.');
        }

        if ($component->type === JoinType::FULL) {
            throw new UnsupportedFeatureException('MariaDB does not support FULL joins; it would read FULL as a table alias and run an inner join.');
        }

        return parent::render($component);
    }
}
