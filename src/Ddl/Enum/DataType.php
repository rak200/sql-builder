<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl\Enum;

/**
 * Enum DataType
 * Defines common SQL column data types for MySQL/MariaDB.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
enum DataType: string
{
    // --- Numeric ---
    /** The smallest integer type: `TINYINT`. */
    case TinyInt = 'TINYINT';

    /** A small integer: `SMALLINT`. */
    case SmallInt = 'SMALLINT';

    /** A medium integer: `MEDIUMINT`. */
    case MediumInt = 'MEDIUMINT';

    /** The standard integer: `INT`. */
    case Int = 'INT';

    /** The largest integer type: `BIGINT`. */
    case BigInt = 'BIGINT';

    /** Single-precision floating point: `FLOAT`. */
    case Float = 'FLOAT';

    /** Double-precision floating point: `DOUBLE`. */
    case Double = 'DOUBLE';

    /** An exact fixed-point number: `DECIMAL`. */
    case Decimal = 'DECIMAL';

    // --- String ---
    /** A fixed-length string: `CHAR`. */
    case Char = 'CHAR';

    /** A variable-length string up to a maximum length: `VARCHAR`. */
    case VarChar = 'VARCHAR';

    /** Text, in the smallest of the four sizes: `TINYTEXT`. */
    case TinyText = 'TINYTEXT';

    /** Text: `TEXT`. */
    case Text = 'TEXT';

    /** Text, in the second-largest of the four sizes: `MEDIUMTEXT`. */
    case MediumText = 'MEDIUMTEXT';

    /** Text, in the largest of the four sizes: `LONGTEXT`. */
    case LongText = 'LONGTEXT';

    // --- Binary ---
    /** Binary data, in the smallest of the four sizes: `TINYBLOB`. */
    case TinyBlob = 'TINYBLOB';

    /** Binary data: `BLOB`. */
    case Blob = 'BLOB';

    /** Binary data, in the second-largest of the four sizes: `MEDIUMBLOB`. */
    case MediumBlob = 'MEDIUMBLOB';

    /** Binary data, in the largest of the four sizes: `LONGBLOB`. */
    case LongBlob = 'LONGBLOB';

    // --- Date / Time ---
    /** A calendar date: `DATE`. */
    case Date = 'DATE';

    /** A time of day: `TIME`. */
    case Time = 'TIME';

    /** A date and a time of day: `DATETIME`. */
    case DateTime = 'DATETIME';

    /** A point in time: `TIMESTAMP`. */
    case Timestamp = 'TIMESTAMP';

    /** A year: `YEAR`. */
    case Year = 'YEAR';

    // --- Other ---
    /** True or false: `BOOLEAN`. */
    case Boolean = 'BOOLEAN';

    /** A JSON document: `JSON`. */
    case Json = 'JSON';

    /** A UUID, simulated as `BINARY(16)` where the engine has no native type. */
    case Uuid = 'UUID';
}
