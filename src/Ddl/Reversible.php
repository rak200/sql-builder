<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * A DDL statement that can say which statement undoes it: a {@see Table}, an {@see Index}, a
 * {@see View}, a {@see Sequence} or a {@see Schema}.
 *
 * A list of them is undone by each one's reverse, the last first, so that what was created last, and
 * may depend on what came before it, goes first.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
interface Reversible extends ExpressionInterface
{
    /**
     * The statement that undoes this one, as a new builder; this one is left as it was.
     *
     * A statement is reversed from what it holds. One that creates, adds or renames holds what its
     * reverse needs. One that drops what it holds no definition of, or that changes what it holds
     * only as it will be, cannot be reversed.
     *
     * @throws IrreversibleException when the statement does not hold what undoing it takes
     */
    public function reverse(): static;

    /** Render the statement with a specific dialect. */
    public function toSql(Dialect $dialect): string;
}
