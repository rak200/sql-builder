<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb;

/**
 * What the schema in `schema.table` is to {@see MariaDbDialect}, as MariaDB has no schemas inside a
 * database.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum SchemaNames
{
    /** A prefix of the table's name: `rep.t` is the table `rep_t` of the current database. */
    case Prefix;

    /** A database: `rep.t` is the table `t` of the database `rep`. */
    case Database;
}
