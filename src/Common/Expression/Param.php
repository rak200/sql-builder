<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * Declarative placeholder for a prepared-statement parameter.
 *
 * Carries a key, an `int` or a `string`, and an optional default value. Every
 * appearance renders `?` with an entry of its own, each carrying the value of
 * the key's first appearance, and {@see PreparedStatement::bind()} changes all
 * of them at once. The two kinds of key behave the same: a key labels a value,
 * and never names a position in the SQL.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Param extends Expr
{
    /**
     * Declare a placeholder under a key, with the value it binds by default.
     *
     * @param int|string $key   the label `PreparedStatement::bind()` rebinds it by
     * @param mixed      $value initial bound value; can be changed later through
     *                          {@see PreparedStatement::bind()}
     */
    public function __construct(
        /** The key that names this value, which `PreparedStatement::bind()` rebinds wherever it appears. */
        public readonly int|string $key,
        /** The value bound when the placeholder is first emitted. */
        public readonly mixed $value = null
    ) {}
}
