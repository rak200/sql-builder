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
    case Sets = 'GROUPING SETS';
    case Rollup = 'ROLLUP';
    case Cube = 'CUBE';
}
