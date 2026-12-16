<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SequenceRenderer as BaseSequenceRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite sequence renderer, which always refuses.
 *
 * SQLite has no sequences: an auto-increment primary key is the one value it generates.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class SequenceRenderer extends BaseSequenceRenderer
{
    /** Refuse the statement, which SQLite does not implement. */
    public function render(Sequence $component): string
    {
        throw new UnsupportedFeatureException('SQLite has no sequences; use autoIncrement() on the primary key instead.');
    }
}
