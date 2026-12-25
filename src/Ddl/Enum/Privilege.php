<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl\Enum;

use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\Revoke;

/**
 * What a {@see Grant} lets a user do, and a {@see Revoke} no longer does.
 *
 * MariaDB and PostgreSQL share the first seven. The rest are one engine's own, and the other's dialect
 * refuses them.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum Privilege: string
{
    /** Read the rows, or the last value a sequence gave. */
    case Select = 'SELECT';

    /** Add rows, or on MariaDB, beside `Select`, take a sequence's next value and set it. */
    case Insert = 'INSERT';

    /** Change rows, or on PostgreSQL take a sequence's next value and set it. */
    case Update = 'UPDATE';

    /** Delete rows. */
    case Delete = 'DELETE';

    /** Make a foreign key that references the table. */
    case References = 'REFERENCES';

    /** Make a trigger on the table. */
    case Trigger = 'TRIGGER';

    /** Every privilege the engine has on what it is granted on, but passing them on. */
    case All = 'ALL PRIVILEGES';

    /** Empty the table with TRUNCATE, on PostgreSQL. MariaDB asks for `Drop` instead. */
    case Truncate = 'TRUNCATE';

    /**
     * On PostgreSQL, reach what a schema holds, which every other privilege in the schema needs, or take
     * a sequence's next value.
     */
    case Usage = 'USAGE';

    /** Create tables in a schema on PostgreSQL, and the table itself, or any table of a database, on MariaDB. */
    case Create = 'CREATE';

    /** Change the table's definition, on MariaDB. */
    case Alter = 'ALTER';

    /** Drop the table or the view, on MariaDB, and empty the table with TRUNCATE. */
    case Drop = 'DROP';

    /** Create and drop the table's indexes, on MariaDB. */
    case Index = 'INDEX';

    /** Create a view, on MariaDB. */
    case CreateView = 'CREATE VIEW';

    /** Read a view's definition, on MariaDB. */
    case ShowView = 'SHOW VIEW';
}
