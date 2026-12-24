<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl\Enum;

use Rak200\SqlBuilder\Ddl\Table;

/**
 * The lock an ALTER TABLE holds on its table while it runs, which {@see Table::lock()} names.
 *
 * Each case is a value of MariaDB's `LOCK`, a clause no other engine has. `None` is a limit: MariaDB
 * refuses the ALTER TABLE, before it changes anything, where it cannot make a change of it while the
 * table is written. `Shared` and `Exclusive` are locks MariaDB takes, even for a change that needs
 * none, and it refuses `Shared` for one that needs the table to itself.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum AlterLock: string
{
    /** The least lock MariaDB can make the changes under, as it takes without the clause. */
    case Default = 'DEFAULT';

    /** No lock: the table is read and written while the changes are made. */
    case None = 'NONE';

    /** A lock that lets the table be read, and holds back what writes to it. */
    case Shared = 'SHARED';

    /** A lock that holds back what reads the table and what writes to it. */
    case Exclusive = 'EXCLUSIVE';
}
