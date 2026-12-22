<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * A date or a date and time moved by a number of units, forward or, for a negative amount, back.
 *
 * A move by months or years that lands past the last day of a month lands on that last day, as
 * MariaDB and PostgreSQL move it: January 31 and one month is February 29 in 2024. SQLite would carry
 * the extra days into the next month, so its dialect steps back over them.
 *
 * Use {@see Expr::dateAdd()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class DateAdd extends Expr
{
    /** The date, or date and time, moved. */
    public readonly ExpressionInterface $expression;

    /** How many units it moves by: a negative amount moves it back. */
    public readonly ExpressionInterface $amount;

    /** Move a value, an expression or a column named by a string, by an amount of a unit. */
    public function __construct(
        mixed $expression,
        ExpressionInterface|int $amount,
        /** The unit the amount counts. */
        public readonly DatePart $unit
    ) {
        $this->expression = self::normalize($expression);
        $this->amount = self::normalize($amount);
    }
}
