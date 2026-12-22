<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * A part of a date or time, as a whole number: `EXTRACT(YEAR FROM x)`.
 *
 * SQLite has no `EXTRACT`, and its dialect reads the part with `STRFTIME()`. PostgreSQL gives the
 * second with its fraction, and its dialect rounds it down to the whole second the other engines
 * give.
 *
 * Use {@see Expr::extract()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Extract extends Expr
{
    /** The date, time or date and time the part is read from. */
    public readonly ExpressionInterface $expression;

    /** Read a part of a value, an expression or a column named by a string. */
    public function __construct(
        /** The part read. */
        public readonly DatePart $part,
        mixed $expression
    ) {
        $this->expression = self::normalize($expression);
    }
}
