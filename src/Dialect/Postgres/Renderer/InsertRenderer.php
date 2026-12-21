<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer as BaseInsertRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Insert;

/**
 * PostgreSQL INSERT renderer.
 *
 * Rejects `ON DUPLICATE KEY UPDATE` because PostgreSQL uses
 * `INSERT ... ON CONFLICT (...) DO UPDATE` instead, and rejects `DO UPDATE` without a conflict
 * target, which PostgreSQL 17 refuses (*ON CONFLICT DO UPDATE requires inference specification or
 * constraint name*). A targetless `DO NOTHING` stays: it covers any conflict.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class InsertRenderer extends BaseInsertRenderer
{
    protected function renderOnDuplicateKeyUpdate(Insert $component): string
    {
        if ($component->onDuplicateKey !== []) {
            throw new UnsupportedFeatureException(
                'PostgreSQL does not support ON DUPLICATE KEY UPDATE; use ON CONFLICT (...) DO UPDATE.'
            );
        }

        return '';
    }

    /** Render ON CONFLICT, refusing DO UPDATE without a conflict target, columns or a constraint. */
    protected function renderOnConflict(Insert $component): string
    {
        if ($component->conflictColumns === [] && $component->conflictConstraint === null && !$component->conflictDoNothing) {
            throw new UnsupportedFeatureException('PostgreSQL requires a conflict target for ON CONFLICT DO UPDATE; name the columns in onConflict().');
        }

        return parent::renderOnConflict($component);
    }
}
