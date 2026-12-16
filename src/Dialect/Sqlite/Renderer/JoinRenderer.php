<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Join;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JoinRenderer as BaseJoinRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite JOIN renderer.
 *
 * Refuses a `LATERAL` join, which SQLite has no form of.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class JoinRenderer extends BaseJoinRenderer
{
    /** Render a JOIN clause, refusing a LATERAL one. */
    public function render(Join $component): string
    {
        if ($component->lateral) {
            throw new UnsupportedFeatureException('SQLite does not support LATERAL joins.');
        }

        return parent::render($component);
    }
}
