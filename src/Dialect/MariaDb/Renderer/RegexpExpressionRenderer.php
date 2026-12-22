<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Dialect\Renderer\Common\RegexpExpressionRenderer as BaseRegexpExpressionRenderer;

/**
 * MariaDB regular-expression renderer.
 *
 * Puts the pattern behind `(?-i)`, or behind `(?i)` where the match ignores case. MariaDB's `REGEXP`
 * otherwise follows the collation, which ignores case by default, so the same pattern would match
 * differently on two columns; a flag at the start of the pattern overrides the collation, on 10.5,
 * 11.8 and 13.1 alike.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class RegexpExpressionRenderer extends BaseRegexpExpressionRenderer
{
    /** The match, its pattern behind the flag that says whether it ignores case. */
    protected function renderMatch(string $subject, string $pattern, bool $caseInsensitive): string
    {
        $flag = $caseInsensitive ? '(?i)' : '(?-i)';

        return "{$subject} REGEXP CONCAT('{$flag}', {$pattern})";
    }
}
