<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * Text joined end to end, NULL when any part is NULL, as the standard `||` joins it.
 *
 * The default dialect, PostgreSQL and SQLite write `||`, and MariaDB `CONCAT()`, as its `||` is a
 * logical OR. PostgreSQL casts the first part to `TEXT`, as its `||` takes no two operands of which
 * neither is text, so every `||` after it takes any type.
 *
 * Use {@see Expr::concat()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Concat extends Expr
{
    /**
     * The parts, in the order they are joined.
     *
     * @var non-empty-list<ExpressionInterface>
     */
    public readonly array $parts;

    /**
     * Join parts end to end, each normalised: an expression passes through, a string is a column and
     * any other scalar is a value.
     *
     * @throws InvalidArgumentException when no part is given
     */
    public function __construct(mixed ...$parts)
    {
        $normalized = [];

        foreach ($parts as $part) {
            $normalized[] = self::normalize($part);
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('concat() takes at least one part.');
        }

        $this->parts = $normalized;
    }
}
