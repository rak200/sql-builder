<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\UniqueKeyRenderer as BaseUniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * PostgreSQL UNIQUE renderer.
 *
 * Renders `NULLS [NOT] DISTINCT` from PostgreSQL 15, the version that brought it, and refuses it for
 * an earlier version or none.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UniqueKeyRenderer extends BaseUniqueKeyRenderer
{
    protected function renderNullsDistinct(UniqueKey $component): string
    {
        if ($component->nullsDistinct !== null && !$this->dialect->supports(Feature::NullsDistinct)) {
            throw UnsupportedFeatureException::forVersion($this->dialect, Feature::NullsDistinct, 'PostgreSQL', 'NULLS [NOT] DISTINCT on a UNIQUE constraint');
        }

        return parent::renderNullsDistinct($component);
    }
}
