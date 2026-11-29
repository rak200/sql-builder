<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Enum\Sort;

use Rak200\SqlBuilder\Common\Order;

/**
 * NULL placement options for ORDER BY clauses.
 *
 * Controls whether NULL values appear before or after non-NULL values
 * when used as the optional third argument to {@see Order}.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Nulls: string
{
    /** Place NULL values before non-NULL values. */
    case FIRST = 'NULLS FIRST';

    /** Place NULL values after non-NULL values. */
    case LAST = 'NULLS LAST';
}
