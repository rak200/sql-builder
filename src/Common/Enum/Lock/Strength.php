<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Enum\Lock;

/**
 * The lock a SELECT takes on each row it reads, from `Select::forUpdate()` or `Select::forShare()`,
 * held until the transaction ends.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Strength: string
{
    /** No other transaction updates, deletes or locks the row: `FOR UPDATE`. */
    case Update = 'FOR UPDATE';

    /**
     * Other transactions read the row and share the lock, and none updates or deletes it:
     * `FOR SHARE`, which MariaDB writes `LOCK IN SHARE MODE`.
     */
    case Share = 'FOR SHARE';
}
