<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expression\NextValue as NextValueExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\NextValueExpressionRenderer as BaseNextValueExpressionRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite next-value renderer, which always refuses, as SQLite has no sequence to read.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class NextValueExpressionRenderer extends BaseNextValueExpressionRenderer
{
    /** Refuse the expression: SQLite has no sequences. */
    public function render(NextValueExpression $component): string
    {
        throw new UnsupportedFeatureException('SQLite has no sequences; use autoIncrement() on the primary key instead.');
    }
}
