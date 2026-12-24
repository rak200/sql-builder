<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl\Enum;

use Rak200\SqlBuilder\Ddl\Table;

/**
 * How MariaDB makes the changes of an ALTER TABLE, which {@see Table::algorithm()} names.
 *
 * Each case is a value of MariaDB's `ALGORITHM`, a clause no other engine has. `Instant`, `NoCopy` and
 * `Inplace` are limits, each of more work than the one before it: MariaDB makes a change with the
 * least work it can, and refuses the ALTER TABLE, before it changes anything, where one takes more
 * than the limit. `Copy` is no limit: MariaDB copies the table for it, whatever the changes need.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum AlterAlgorithm: string
{
    /** The least work MariaDB can make the changes with, as without the clause, where the session sets no `alter_algorithm`. */
    case Default = 'DEFAULT';

    /** A change to the table's definition alone, however many rows it holds. */
    case Instant = 'INSTANT';

    /** Work inside the table that does not build it again, such as building an index. */
    case NoCopy = 'NOCOPY';

    /** Work inside the storage engine, which may build the whole table again. */
    case Inplace = 'INPLACE';

    /** A copy of every row to a new table, which then takes the place of the old one. */
    case Copy = 'COPY';
}
