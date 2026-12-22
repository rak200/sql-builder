<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expr;

/**
 * Whether a JSON document holds a scalar: {@see Expr::jsonContains()}.
 *
 * The document holds it where it is that scalar, or an array with the scalar as one of its own
 * elements; an object's members are not searched. Types must match, so the string `'1'` is not the
 * number 1, while the numbers 1 and 1.0 are one number. A NULL document gives NULL.
 *
 * PostgreSQL writes `@>` on `jsonb` and MariaDB `JSON_CONTAINS()`, each given the value as JSON
 * text. SQLite has no such operator, and its dialect searches the array with `json_each()`. MariaDB
 * also searches an array inside the array, which PostgreSQL and SQLite do not: there `[["php"]]`
 * holds `'php'`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class JsonContains extends Expr
{
    /**
     * Test a document for a scalar.
     *
     * @throws InvalidArgumentException for a float that is not finite, or a string that is not valid
     *                                  UTF-8, neither of which JSON can hold
     */
    public function __construct(
        /** The document, and the path of the value searched. */
        public readonly Json $json,
        /** The scalar searched for. */
        public readonly bool|float|int|string|null $value
    ) {
        if (is_float($value) && !is_finite($value)) {
            throw new InvalidArgumentException('A JSON number must be finite.');
        }

        if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('A JSON string must be valid UTF-8.');
        }
    }

    /**
     * The value as JSON text, as PostgreSQL's `@>` and MariaDB's `JSON_CONTAINS()` take it. A float
     * keeps its decimal point, so 1.0 is written `1.0`.
     */
    public function jsonValue(): string
    {
        // The constructor refused the two values json_encode() fails on.
        return json_encode($this->value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
