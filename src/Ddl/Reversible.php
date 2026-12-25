<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Common\Statement;

/**
 * A DDL {@see Statement} that can say which statement undoes it: a {@see Table}, an {@see Index}, a
 * {@see View}, a {@see Sequence}, an {@see EnumType}, a {@see Schema}, a {@see Grant} or a {@see Revoke}.
 *
 * A list of them is undone by each one's reverse, the last first, so that what was created last, and
 * may depend on what came before it, goes first.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
interface Reversible extends Statement
{
    /**
     * The statement that undoes this one, as a new builder; this one is left as it was. It is of the
     * same class, but for a {@see Grant}, which a {@see Revoke} undoes.
     *
     * A statement is reversed from what it holds. One that creates, adds or renames holds what its
     * reverse needs. One that drops what it holds no definition of, or that changes what it holds
     * only as it will be, cannot be reversed.
     *
     * @throws IrreversibleException when the statement does not hold what undoing it takes
     */
    public function reverse(): self;
}
