<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Common\LikeExpressionRenderer as BaseLikeExpressionRenderer;

/**
 * PostgreSQL LIKE renderer.
 *
 * Spells a match that ignores case `ILIKE`, which folds case by the database's locale, accented
 * letters included, where the other dialects lower both sides.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class LikeExpressionRenderer extends BaseLikeExpressionRenderer
{
    /** The match, `ILIKE` where it ignores case. */
    protected function renderMatch(string $subject, string $pattern, bool $caseInsensitive): string
    {
        return $subject . ($caseInsensitive ? ' ILIKE ' : ' LIKE ') . $pattern;
    }
}
