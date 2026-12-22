<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Common\RegexpExpressionRenderer as BaseRegexpExpressionRenderer;

/**
 * PostgreSQL regular-expression renderer.
 *
 * Spells the match `~`, which is case-sensitive, and `~*` where it ignores case: PostgreSQL has no
 * `REGEXP` operator.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class RegexpExpressionRenderer extends BaseRegexpExpressionRenderer
{
    /** The match, `~*` where it ignores case. */
    protected function renderMatch(string $subject, string $pattern, bool $caseInsensitive): string
    {
        return $subject . ($caseInsensitive ? ' ~* ' : ' ~ ') . $pattern;
    }
}
