<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Fixtures;

use DateTimeImmutable;
use Stringable;

/**
 * A date and time with a string of its own, as a date library's class has, which reads differently
 * from the text a dialect writes for a date.
 *
 * @internal
 */
final class StringableDate extends DateTimeImmutable implements Stringable
{
    public function __toString(): string
    {
        return $this->format('d/m/Y H:i');
    }
}
