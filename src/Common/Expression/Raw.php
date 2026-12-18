<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;

/**
 * Raw SQL expression that is passed through without quoting or escaping.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Raw extends Expr
{
    /**
     * Embed SQL verbatim, without quoting or escaping.
     *
     * @param literal-string $sql raw SQL string to embed verbatim, which the analyser holds to text
     *                            written in the code
     */
    public function __construct(
        /** The SQL, emitted as written. */
        public readonly string $sql
    ) {}
}
