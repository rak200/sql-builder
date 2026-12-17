<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Expression\Regexp as RegexpExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RegexpExpressionRenderer as BaseRegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite regular-expression renderer.
 *
 * Refuses a match that ignores case. SQLite's `REGEXP` calls the application's `regexp()` function,
 * and implements nothing behind it, so only that function knows how a pattern says to ignore case.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class RegexpExpressionRenderer extends BaseRegexpExpressionRenderer
{
    /** Render a regular-expression match, or refuse one that ignores case. */
    public function render(RegexpExpression $component): string
    {
        if ($component->caseInsensitive) {
            throw new UnsupportedFeatureException("SQLite does not support a regexp() that ignores case: its REGEXP calls the application's regexp() function, so write that function's own flag in the pattern.");
        }

        return parent::render($component);
    }
}
