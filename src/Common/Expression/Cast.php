<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Enum\CastType;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * A value converted to a type, `CAST(x AS type)`, with the type named as each engine names it.
 *
 * SQLite has no date or time types, and reads a `DATE` cast as a number, so its dialect converts to
 * {@see CastType::Date}, {@see CastType::DateTime} and {@see CastType::Time} with SQLite's own
 * `DATE()`, `DATETIME()` and `TIME()`.
 *
 * Use {@see Expr::cast()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Cast extends Expr
{
    /** The value converted. */
    public readonly ExpressionInterface $expression;

    /** Convert a value, an expression or a column named by a string, to a type. */
    public function __construct(
        mixed $expression,
        /** The type the value is converted to. */
        public readonly CastType $type
    ) {
        $this->expression = self::normalize($expression);
    }
}
