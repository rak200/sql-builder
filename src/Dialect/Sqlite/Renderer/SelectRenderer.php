<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer as BaseSelectRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * SQLite SELECT renderer.
 *
 * Refuses a lock: SQLite has no row locks, and rejects `FOR UPDATE` as a syntax error. A transaction
 * that writes locks the whole database instead, and one begun with `BEGIN IMMEDIATE` takes that
 * lock before its first read.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SelectRenderer extends BaseSelectRenderer
{
    /** The modifier after `SELECT`, refusing `DISTINCT ON`, which SQLite has no form of. */
    protected function renderDistinct(Select $component): string
    {
        if (!$component->distinctOn->isEmpty()) {
            throw new UnsupportedFeatureException('SQLite does not support DISTINCT ON; number the rows of each group with ROW_NUMBER() OVER (PARTITION BY the DISTINCT ON expressions ORDER BY the rest of the ORDER BY) in a derived table, and keep the rows numbered 1.');
        }

        return parent::renderDistinct($component);
    }

    /** Refuse the locking clause. */
    protected function renderLock(Select $component): string
    {
        if ($component->lock !== null) {
            throw new UnsupportedFeatureException('SQLite does not lock rows: a transaction that writes locks the whole database, and one begun with BEGIN IMMEDIATE takes that lock before its first read.');
        }

        return '';
    }
}
