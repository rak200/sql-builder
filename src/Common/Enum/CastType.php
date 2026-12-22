<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Enum;

use Rak200\SqlBuilder\Common\Expr;

/**
 * The type {@see Expr::cast()} converts a value to, named by each dialect as its engine names it.
 *
 * The conversion is the engine's own: how a number with a fraction becomes an integer, or what text
 * that is not a date becomes, differs between engines, as the expressions page of the docs measures.
 *
 * There is no decimal type, as no one spelling gives one answer: without a precision, MariaDB casts
 * to `DECIMAL(10,0)`, so 1.239 gives 1 and a number of more digits is cut to 9999999999 without an
 * error, where PostgreSQL keeps every digit and SQLite gives a floating-point number.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum CastType
{
    /** A 64-bit integer: `SIGNED` on MariaDB, `BIGINT` on PostgreSQL, `INTEGER` on SQLite. */
    case Integer;

    /**
     * A double-precision floating-point number: `DOUBLE` on MariaDB, `DOUBLE PRECISION` on
     * PostgreSQL, `REAL` on SQLite.
     */
    case Double;

    /** Text: `CHAR` on MariaDB, whose `CAST` takes no `TEXT`, and `TEXT` on PostgreSQL and SQLite. */
    case Text;

    /** A date: `DATE`, and SQLite's `DATE()`, as SQLite reads a `DATE` cast as a number. */
    case Date;

    /**
     * A date and a time of day, with no time zone: `DATETIME` on MariaDB, `TIMESTAMP` on
     * PostgreSQL, and SQLite's `DATETIME()`.
     */
    case DateTime;

    /** A time of day: `TIME`, and SQLite's `TIME()`. */
    case Time;
}
