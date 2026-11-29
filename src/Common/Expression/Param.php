<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * Declarative placeholder for a prepared-statement parameter.
 *
 * Carries a key (`int` for positional, `string` for named) and an optional
 * default value. The key drives reuse semantics in the binder:
 * - String keys → `:name` on every dialect; reused, single array entry.
 * - Int keys + Postgres → `$N`; reused natively, single array entry.
 * - Int keys + MariaDB/MySQL → fresh `?` per occurrence, value duplicated.
 *
 * The default value is bound when the placeholder is first emitted. Callers
 * can override values per run via the resulting
 * {@see PreparedStatement::$parameters} array.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Param extends Expr
{
    /**
     * Declare a placeholder, positional or named, with the value it binds by default.
     *
     * @param int|string $key   positional index (int) or named key (string)
     * @param mixed      $value initial bound value; can be overridden later via
     *                          {@see PreparedStatement::$parameters}
     */
    public function __construct(
        /** The placeholder: an `int` is positional, a `string` is named. */
        public readonly int|string $key,
        /** The value bound when the placeholder is first emitted. */
        public readonly mixed $value = null
    ) {}
}
