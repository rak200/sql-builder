<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ViewRenderer as BaseViewRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite view renderer.
 *
 * Refuses `OR REPLACE`, as SQLite creates a view or leaves the one that is there, `WITH CHECK
 * OPTION`, as a view there is read-only, and DROP VIEW's `CASCADE` and `RESTRICT`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class ViewRenderer extends BaseViewRenderer
{
    /** Render CREATE VIEW, refusing OR REPLACE and WITH CHECK OPTION. */
    protected function renderCreate(View $component): string
    {
        if ($component->orReplace) {
            throw new UnsupportedFeatureException('SQLite does not support CREATE OR REPLACE VIEW; drop the view first, or use ifNotExists().');
        }

        if ($component->withCheckOption) {
            throw new UnsupportedFeatureException('SQLite does not support WITH CHECK OPTION, as its views are read-only.');
        }

        return parent::renderCreate($component);
    }

    /** Render DROP VIEW, refusing CASCADE and RESTRICT. */
    protected function renderDrop(View $component): string
    {
        if ($component->cascade || $component->restrict) {
            throw new UnsupportedFeatureException('SQLite DROP VIEW does not support CASCADE / RESTRICT.');
        }

        return parent::renderDrop($component);
    }
}
