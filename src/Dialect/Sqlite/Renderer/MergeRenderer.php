<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\MergeRenderer as BaseMergeRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;

/**
 * SQLite MERGE renderer, which always refuses.
 *
 * SQLite has no MERGE. {@see Insert::onConflict()} covers the insert-or-update half of it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class MergeRenderer extends BaseMergeRenderer
{
    /** Refuse the statement, which SQLite does not implement. */
    public function render(Merge $component): string
    {
        throw new UnsupportedFeatureException('SQLite does not support MERGE; use Insert::onConflict() instead.');
    }
}
