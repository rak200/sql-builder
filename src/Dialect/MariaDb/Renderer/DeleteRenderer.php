<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer as BaseDeleteRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;

/**
 * MariaDB DELETE renderer.
 *
 * Rejects PostgreSQL-only `DELETE ... USING`, and reads from the dialect's
 * version what MariaDB added later: `RETURNING`, from 10.0.5, and an alias on
 * the table, from 11.6, each refused for an earlier version or none.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DeleteRenderer extends BaseDeleteRenderer
{
    /** Render a DELETE, once its table's alias is one the dialect's version runs. */
    public function render(Delete $component): string
    {
        if ($component->table?->alias !== null && !$this->dialect->supports(Feature::DeleteAlias)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::DeleteAlias, 'MariaDB', 'an alias on DELETE');
        }

        return parent::render($component);
    }

    protected function renderUsing(Delete $component): string
    {
        if ($component->using !== []) {
            throw new UnsupportedFeatureException('MariaDB does not support DELETE ... USING; use a JOIN-style multi-table DELETE.');
        }

        return '';
    }

    protected function renderReturning(Delete $component): string
    {
        if ($component->returning !== [] && !$this->dialect->supports(Feature::DeleteReturning)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::DeleteReturning, 'MariaDB', 'RETURNING on DELETE');
        }

        return parent::renderReturning($component);
    }
}
