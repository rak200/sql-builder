<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Enum;

use Rak200\SqlBuilder\Common\Expression\Grouping;

/**
 * Grouping extension keyword used in `GROUP BY <mode> (...)`.
 *
 * Maps directly to the SQL keyword emitted by
 * {@see Grouping}.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum GroupingMode: string
{
    /** One grouping per argument: `GROUPING SETS ((a, b), (a), ())`. */
    case Sets = 'GROUPING SETS';

    /** Groupings that drop the trailing column one at a time, down to the grand total. */
    case Rollup = 'ROLLUP';

    /** A grouping for every combination of the columns. */
    case Cube = 'CUBE';
}
