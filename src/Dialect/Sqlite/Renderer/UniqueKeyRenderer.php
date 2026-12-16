<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\UniqueKeyRenderer as BaseUniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite UNIQUE renderer.
 *
 * Refuses `NULLS [NOT] DISTINCT`, which SQLite has no form of: two NULLs are always distinct there.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UniqueKeyRenderer extends BaseUniqueKeyRenderer
{
    /** Refuse NULLS DISTINCT and NULLS NOT DISTINCT. */
    protected function renderNullsDistinct(UniqueKey $component): string
    {
        if ($component->nullsDistinct !== null) {
            throw new UnsupportedFeatureException('SQLite does not support NULLS [NOT] DISTINCT on UNIQUE constraints.');
        }

        return '';
    }
}
