<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl\Enum;

use Rak200\SqlBuilder\Ddl\PrivilegeStatement;

/**
 * What the privileges of a {@see PrivilegeStatement} are on.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum PrivilegeTarget
{
    /** One table or view, from {@see PrivilegeStatement::on()}. */
    case Table;

    /** Every table and view of a schema, from {@see PrivilegeStatement::onAllTables()}. */
    case AllTables;

    /** The tables and views a schema comes to have, from {@see PrivilegeStatement::onFutureTables()}. */
    case FutureTables;

    /** One sequence, from {@see PrivilegeStatement::onSequence()}. */
    case Sequence;

    /** Every sequence of a schema, from {@see PrivilegeStatement::onAllSequences()}. */
    case AllSequences;

    /** The sequences a schema comes to have, from {@see PrivilegeStatement::onFutureSequences()}. */
    case FutureSequences;

    /** A schema itself, from {@see PrivilegeStatement::onSchema()}. */
    case Schema;
}
