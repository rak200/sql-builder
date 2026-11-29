<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Enum\Sort;

use Rak200\SqlBuilder\Common\Order;

/**
 * Sort direction options for ORDER BY clauses.
 *
 * Used as the type-safe direction argument to {@see Order}.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Direction: string
{
    /** Sort rows in ascending order (smallest to largest). */
    case ASC = 'ASC';

    /** Sort rows in descending order (largest to smallest). */
    case DESC = 'DESC';
}
