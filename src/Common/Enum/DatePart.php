<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Enum;

use Rak200\SqlBuilder\Common\Expr;

/**
 * A field of a date and time: the part {@see Expr::extract()} reads, and the unit
 * {@see Expr::dateAdd()} counts in.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum DatePart: string
{
    /** The year. */
    case Year = 'YEAR';

    /** The month, from 1 to 12. */
    case Month = 'MONTH';

    /** The day of the month, from 1 to 31. */
    case Day = 'DAY';

    /** The hour, from 0 to 23. */
    case Hour = 'HOUR';

    /** The minute, from 0 to 59. */
    case Minute = 'MINUTE';

    /** The second, from 0 to 59, in whole seconds. */
    case Second = 'SECOND';
}
