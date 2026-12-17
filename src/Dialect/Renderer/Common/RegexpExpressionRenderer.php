<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Regexp as RegexpExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see RegexpExpression} as `(subject REGEXP pattern)`, and ignoring case as
 * `(subject REGEXP CONCAT('(?i)', pattern))`, the flag PCRE reads at the start of a pattern.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class RegexpExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a regular-expression match, with its alias where it is projected. */
    public function render(RegexpExpression $component): string
    {
        $sql = '(' . $this->renderMatch(
            $this->dialect->renderExpression($component->subject),
            $this->dialect->renderExpression($component->pattern),
            $component->caseInsensitive
        ) . ')';

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** The match of a rendered subject and pattern, the pattern behind `(?i)` where it ignores case. */
    protected function renderMatch(string $subject, string $pattern, bool $caseInsensitive): string
    {
        return $caseInsensitive ? "{$subject} REGEXP CONCAT('(?i)', {$pattern})" : "{$subject} REGEXP {$pattern}";
    }
}
