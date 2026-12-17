<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Common;

use Rak200\SqlBuilder\Common\Expression\Like as LikeExpression;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see LikeExpression} as `(subject LIKE pattern)`, and ignoring case as
 * `(LOWER(subject) LIKE LOWER(pattern))`, with `ESCAPE 'c'` after the pattern where the match names
 * an escape character.
 *
 * The escape character is written inline under `prepare()` too, as it is the statement's own and
 * never a value. The subject renders before the pattern, the order a binder records placeholders in.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class LikeExpressionRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a LIKE match, with its escape character, and with its alias where it is projected. */
    public function render(LikeExpression $component): string
    {
        $sql = $this->renderMatch(
            $this->dialect->renderExpression($component->subject),
            $this->dialect->renderExpression($component->pattern),
            $component->caseInsensitive
        );

        if ($component->escape !== null) {
            $sql .= ' ESCAPE ' . $this->dialect->quoteValue($component->escape);
        }

        $sql = "({$sql})";

        if ($component->alias !== null && $this->dialect->isProjection($component)) {
            $sql .= ' AS ' . $this->dialect->quoteIdentifier($component->alias);
        }

        return $sql;
    }

    /** The match of a rendered subject and pattern, both lowered where it ignores case. */
    protected function renderMatch(string $subject, string $pattern, bool $caseInsensitive): string
    {
        return $caseInsensitive ? "LOWER({$subject}) LIKE LOWER({$pattern})" : "{$subject} LIKE {$pattern}";
    }
}
