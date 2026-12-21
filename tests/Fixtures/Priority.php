<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Fixtures;

/**
 * An int-backed enum.
 *
 * @internal
 */
enum Priority: int
{
    case High = 3;
}
