<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * A regular-expression match that may ignore case, rendered the way the dialect spells it.
 *
 * PostgreSQL writes `~`, or `~*` ignoring case. MariaDB writes `REGEXP` with the pattern behind
 * `(?-i)`, or `(?i)` ignoring case, so that the match does not follow the column's collation, and
 * the default dialect writes `REGEXP`, behind `(?i)` ignoring case. SQLite writes `REGEXP`, which
 * calls the application's `regexp()` function, and refuses to ignore case, which only that
 * function can say.
 *
 * Use {@see Expr::regexp()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Regexp extends Expr
{
    /**
     * Match a subject against a regular expression.
     *
     * @param ExpressionInterface $subject         what is matched, usually a column
     * @param ExpressionInterface $pattern         the regular expression
     * @param bool                $caseInsensitive whether the match ignores case
     */
    public function __construct(
        /** What is matched, usually a column. */
        public readonly ExpressionInterface $subject,
        /** The regular expression. */
        public readonly ExpressionInterface $pattern,
        /** Whether the match ignores case. */
        public readonly bool $caseInsensitive = false
    ) {}
}
