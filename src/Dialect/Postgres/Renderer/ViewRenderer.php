<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ViewRenderer as BaseViewRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * PostgreSQL view renderer.
 *
 * Refuses `CREATE VIEW IF NOT EXISTS`: for views PostgreSQL has `CREATE OR REPLACE VIEW` and no
 * `IF NOT EXISTS`, which 17 rejects as a syntax error. `DROP VIEW IF EXISTS` renders as usual.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ViewRenderer extends BaseViewRenderer
{
    /** Render CREATE VIEW, refusing IF NOT EXISTS. */
    protected function renderCreate(View $component): string
    {
        if ($component->ifNotExists) {
            throw new UnsupportedFeatureException('PostgreSQL does not support CREATE VIEW IF NOT EXISTS; use orReplace().');
        }

        return parent::renderCreate($component);
    }
}
