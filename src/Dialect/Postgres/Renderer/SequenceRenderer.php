<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SequenceRenderer as BaseSequenceRenderer;

/**
 * PostgreSQL sequence renderer.
 *
 * Writes `noCache()` as `CACHE 1`: PostgreSQL has no `NO CACHE`, which 17 rejects as a syntax error,
 * and a cache of one value, its default, preallocates none.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SequenceRenderer extends BaseSequenceRenderer
{
    /** `CACHE 1`, the cache that holds no value but the next. */
    protected function renderNoCache(): string
    {
        return 'CACHE 1';
    }
}
