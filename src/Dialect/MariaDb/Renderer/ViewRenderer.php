<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ViewRenderer as BaseViewRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB / MySQL view renderer.
 *
 * Refuses `CREATE TEMPORARY VIEW`: MariaDB has temporary tables and no temporary views, and 11.8 and
 * 13.1 reject the statement as a syntax error.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ViewRenderer extends BaseViewRenderer
{
    /** Render CREATE VIEW, refusing TEMPORARY. */
    protected function renderCreate(View $component): string
    {
        if ($component->temporary) {
            throw new UnsupportedFeatureException('MariaDB does not support CREATE TEMPORARY VIEW.');
        }

        return parent::renderCreate($component);
    }
}
