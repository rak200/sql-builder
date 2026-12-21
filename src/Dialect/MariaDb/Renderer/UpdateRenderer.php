<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\UpdateRenderer as BaseUpdateRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Update;

/**
 * MariaDB UPDATE renderer.
 *
 * Rejects PostgreSQL-only `UPDATE ... FROM`, and renders `RETURNING` from
 * MariaDB 13.0, the version that brought it, refusing it for an earlier
 * version or none.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UpdateRenderer extends BaseUpdateRenderer
{
    protected function renderFrom(Update $component): string
    {
        if ($component->from !== []) {
            throw new UnsupportedFeatureException('MariaDB does not support UPDATE ... FROM; use a JOIN-style multi-table UPDATE.');
        }

        return '';
    }

    protected function renderReturning(Update $component): string
    {
        if ($component->returning !== [] && !$this->dialect->supports(Feature::UpdateReturning)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::UpdateReturning, 'MariaDB', 'RETURNING on UPDATE');
        }

        return parent::renderReturning($component);
    }
}
