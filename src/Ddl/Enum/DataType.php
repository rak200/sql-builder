<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl\Enum;

/**
 * The types a column is declared with.
 *
 * Each case is named as MariaDB names it, but for `Jsonb`, `TimestampTz` and `Uuid`, and each dialect
 * writes it in its engine's terms.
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

    /**
     * One value of a list, sorted by the order of the list. MariaDB keeps the values in the column, from
     * `Column::values()`: `ENUM('new', 'paid')`. PostgreSQL keeps them in a type apart from the table,
     * which `Column::enumType()` names.
     */
    case Enum = 'ENUM';

    /**
     * Any number of the values of a list, which `Column::values()` gives, written with a comma between
     * each two: `SET('read', 'write')`. MariaDB alone has it.
     */
    case Set = 'SET';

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

    /**
     * `TIMESTAMP`, which is a point in time on MariaDB, kept in UTC and read in the session's time
     * zone, and a date and a time of day on PostgreSQL, as `DateTime` is. `TimestampTz` is a point in
     * time on both.
     */
    case Timestamp = 'TIMESTAMP';

    /**
     * A point in time, read in the session's time zone: `TIMESTAMPTZ` on PostgreSQL and `TIMESTAMP`
     * on MariaDB.
     */
    case TimestampTz = 'TIMESTAMPTZ';

    /** A year: `YEAR`. */
    case Year = 'YEAR';

    // --- Other ---
    /** True or false: `BOOLEAN`. */
    case Boolean = 'BOOLEAN';

    /** A JSON document: `JSON`. */
    case Json = 'JSON';

    /**
     * A JSON document, stored parsed where the engine can: `JSONB` on PostgreSQL, which keeps the
     * last of two equal keys and orders the keys, and `Json` elsewhere.
     */
    case Jsonb = 'JSONB';

    /**
     * A UUID: PostgreSQL's own type, `TEXT` on SQLite, and `BINARY(16)` on MariaDB, unless its dialect
     * is told to keep them in MariaDB's own type.
     */
    case Uuid = 'UUID';

    /**
     * Whether a column of the type holds text in a character set and a collation, its own or its
     * table's: the types of a string, `Enum` and `Set`.
     */
    public function isText(): bool
    {
        return match ($this) {
            self::Char, self::VarChar, self::TinyText, self::Text, self::MediumText, self::LongText, self::Enum, self::Set => true,
            default => false,
        };
    }
}
