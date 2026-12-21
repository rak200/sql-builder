<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Enum\Lock;

/**
 * What a locking SELECT does about a row another transaction holds a lock on that conflicts with
 * its own.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum WaitPolicy: string
{
    /** Wait until the other transaction ends, which is what a lock does unless told otherwise. */
    case Block = '';

    /** Fail at once, from `Select::noWait()`: `NOWAIT`. */
    case NoWait = 'NOWAIT';

    /** Leave the row out of the result, from `Select::skipLocked()`: `SKIP LOCKED`. */
    case SkipLocked = 'SKIP LOCKED';
}
