<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Join;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JoinRenderer as BaseJoinRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB JOIN renderer.
 *
 * Refuses a `LATERAL` join. MariaDB has no lateral derived table: 11.8 and 13.1 both reject the
 * keyword as a syntax error, so rendering it would only move the failure to the server.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JoinRenderer extends BaseJoinRenderer
{
    /** Render a JOIN clause, refusing a LATERAL one. */
    public function render(Join $component): string
    {
        if ($component->lateral) {
            throw new UnsupportedFeatureException('MariaDB does not support LATERAL joins.');
        }

        return parent::render($component);
    }
}
