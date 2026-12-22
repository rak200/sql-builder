<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * A `LIKE` match that may ignore case and name an escape character, rendered the way the dialect
 * spells it.
 *
 * Ignoring case, PostgreSQL writes `subject ILIKE pattern` and the other dialects
 * `LOWER(subject) LIKE LOWER(pattern)`. An escape character renders as `ESCAPE 'c'` after the
 * pattern, inline under `prepare()` too, as it is the statement's own and never a value.
 *
 * Use {@see Expr::contains()}, {@see Expr::startsWith()}, {@see Expr::endsWith()} or
 * {@see Expr::ilike()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Like extends Expr
{
    /**
     * Match a subject against a pattern.
     *
     * @param ExpressionInterface $subject         what is matched, usually a column
     * @param ExpressionInterface $pattern         the pattern, in which `%` and `_` are wildcards
     * @param bool                $caseInsensitive whether the match ignores case
     * @param null|string         $escape          the character that makes the next one in the pattern
     *                                             match itself, or null for none
     *
     * @throws InvalidArgumentException when the escape character is not one character, or is a
     *                                  letter, which `LOWER()` would change in the pattern
     */
    public function __construct(
        /** What is matched, usually a column. */
        public readonly ExpressionInterface $subject,
        /** The pattern, in which `%` and `_` are wildcards. */
        public readonly ExpressionInterface $pattern,
        /** Whether the match ignores case. */
        public readonly bool $caseInsensitive = false,
        /** The character that makes the next one in the pattern match itself, or null for none. */
        public readonly ?string $escape = null
    ) {
        if ($escape !== null && preg_match('/^\P{L}\z/u', $escape) !== 1) {
            throw new InvalidArgumentException("A LIKE escape character is one character that is not a letter, which LOWER() would change in the pattern; got '{$escape}'.");
        }
    }
}
