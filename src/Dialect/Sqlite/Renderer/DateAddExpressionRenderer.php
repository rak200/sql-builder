<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Common\Enum\DatePart;
use Rak200\SqlBuilder\Common\Expression\DateAdd as DateAddExpression;
use Rak200\SqlBuilder\Dialect\Renderer\Common\DateAddExpressionRenderer as BaseDateAddExpressionRenderer;

/**
 * Renders a {@see DateAddExpression} with SQLite's `DATETIME(x, n || ' days')`, which gives the text
 * `YYYY-MM-DD HH:MM:SS`.
 *
 * SQLite moves January 31 by a month to March 2, where MariaDB and PostgreSQL stop at the last day of
 * February. A move by months or years therefore steps back over the days it carried into the next
 * month: when the day of the month changed, it moves back by the day it landed on. That gave
 * PostgreSQL's answer for every day of five years moved by up to 25 months, on SQLite 3.40, 3.46 and
 * 3.54; SQLite's own `'floor'` does the same only from 3.46, and before that gives NULL.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DateAddExpressionRenderer extends BaseDateAddExpressionRenderer
{
    /** `DATETIME(x, n || ' unit')`, stepped back over the days a month or a year carried. */
    protected function renderDateAdd(DateAddExpression $component): string
    {
        $x = fn (): string => $this->dialect->renderExpression($component->expression);
        $moved = fn (): string => $this->dialect->renderExpression($component->amount) . " || ' " . $this->unit($component->unit) . "'";

        if ($component->unit !== DatePart::Month && $component->unit !== DatePart::Year) {
            return 'DATETIME(' . $x() . ', ' . $moved() . ')';
        }

        // Each part renders where it stands, so each value it binds takes its own placeholder.
        return 'DATETIME(' . $x() . ', ' . $moved() . ", '-' || CASE WHEN STRFTIME('%d', " . $x() . ', ' . $moved()
            . ") = STRFTIME('%d', " . $x() . ") THEN 0 ELSE STRFTIME('%d', " . $x() . ', ' . $moved() . ") END || ' days')";
    }

    /** The name SQLite's modifier gives a unit. */
    private function unit(DatePart $unit): string
    {
        return match ($unit) {
            DatePart::Year => 'years',
            DatePart::Month => 'months',
            DatePart::Day => 'days',
            DatePart::Hour => 'hours',
            DatePart::Minute => 'minutes',
            DatePart::Second => 'seconds',
        };
    }
}
