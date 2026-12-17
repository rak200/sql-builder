<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Fixtures;

/**
 * A pure enum, which has no value to bind or quote.
 *
 * @internal
 */
enum Suit
{
    case Hearts;
}
