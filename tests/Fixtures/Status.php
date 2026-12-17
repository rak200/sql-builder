<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Fixtures;

/**
 * A string-backed enum, one of its values holding a quote and a backslash, which the dialects
 * escape differently.
 *
 * @internal
 */
enum Status: string
{
    case Active = 'active';
    case Escaped = "it's C:\\dir";
}
