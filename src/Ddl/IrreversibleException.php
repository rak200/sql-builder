<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use LogicException;

/**
 * Thrown by {@see Reversible::reverse()} when a statement does not hold what undoing it takes, such
 * as a `DROP TABLE`, which holds no definition of the table it drops.
 *
 * It depends on the statement alone, never on a dialect. Such a statement still runs, and what undoes
 * it is written by hand.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class IrreversibleException extends LogicException {}
