<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Ddl\Enum\DataType;

/**
 * What {@see MariaDbDialect} keeps a UUID in: the type of a {@see DataType::Uuid} column, and with it
 * what {@see Expr::uuid()} writes and {@see Expr::uuidColumn()} reads.
 *
 * One option sets the three, so that they agree: the SQL for a `UUID` cannot write to a `BINARY(16)`,
 * and the SQL for the bytes writes some ids to a `UUID` as others, without an error (MDEV-42346).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum UuidStorage
{
    /** The 16 bytes in a `BINARY(16)`, which takes every UUID and orders them as their text. */
    case Binary;

    /**
     * MariaDB's own `UUID` type, which takes the text and gives it back. It orders versions 1 to 5 its
     * own way, and refuses some of version 8 (MDEV-41149).
     */
    case Native;
}
