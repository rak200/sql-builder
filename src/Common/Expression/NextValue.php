<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Ddl\Sequence;

/**
 * The next value of a sequence, rendered the way the dialect spells it.
 *
 * The default dialect writes the standard `NEXT VALUE FOR name`, which MariaDB takes both in a query
 * and as a column DEFAULT; PostgreSQL has no such form and writes `nextval('name')`, the name
 * quoted as an identifier inside the string. The name is resolved and quoted when the expression
 * renders, so one expression serves every dialect.
 *
 * Use {@see Sequence::nextVal()} to construct.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class NextValue extends Expr
{
    /**
     * Reference the next value of a sequence.
     *
     * @param string $sequence the sequence name, optionally schema-qualified
     */
    public function __construct(
        /** The sequence name, optionally schema-qualified. */
        public readonly string $sequence
    ) {}
}
