<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration\Docs;

use LogicException;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use ReflectionClass;
use Throwable;
use UnitEnum;

/**
 * What a statement's value reads as, under one label of its output comment.
 *
 * - A thrown exception reads as its short class name and its message: `Exception: message`.
 * - A string reads as itself, and a prepared statement as its SQL.
 * - Anything with a `toSql()` reads as its SQL, through the label's dialect or the default one.
 * - `sql` and `parameters` read the value prepared through the default dialect, or the prepared
 *   statement itself.
 * - Any other object reads as its short class name, and an array or a scalar as PHP writes it,
 *   lists as `[1, 2]`.
 *
 * @internal
 */
final class Rendering
{
    /**
     * Read a value under a label, or under none.
     *
     * @param string $label a dialect, `sql`, `parameters`, or empty for the default rendering
     */
    public static function of(mixed $value, string $label): string
    {
        try {
            return match ($label) {
                'sql' => self::prepared($value)->sql,
                'parameters' => self::export(self::prepared($value)->parameters),
                '' => self::plain($value, Dialect::default()),
                default => self::rendered($value, self::dialect($label)),
            };
        } catch (Throwable $thrown) {
            return self::thrown($thrown);
        }
    }

    private static function plain(mixed $value, Dialect $dialect): string
    {
        return match (true) {
            $value instanceof Throwable => self::thrown($value),
            is_string($value) => $value,
            $value instanceof PreparedStatement => $value->sql,
            is_object($value) && method_exists($value, 'toSql') => self::rendered($value, $dialect),
            default => self::export($value),
        };
    }

    private static function rendered(mixed $value, Dialect $dialect): string
    {
        if ($value instanceof Throwable) {
            return self::thrown($value);
        }

        if (!is_object($value) || !method_exists($value, 'toSql')) {
            throw new LogicException('A dialect label needs a value that renders, not ' . get_debug_type($value) . '.');
        }

        $sql = $value->toSql($dialect);

        return is_string($sql) ? $sql : throw new LogicException(get_debug_type($value) . '::toSql() returned no string.');
    }

    private static function prepared(mixed $value): PreparedStatement
    {
        if ($value instanceof PreparedStatement) {
            return $value;
        }

        if ($value instanceof Throwable) {
            throw $value;
        }

        if (!is_object($value) || !method_exists($value, 'prepare')) {
            throw new LogicException('sql: and parameters: need a value that prepares, not ' . get_debug_type($value) . '.');
        }

        $prepared = $value->prepare(Dialect::default());

        return $prepared instanceof PreparedStatement
            ? $prepared
            : throw new LogicException(get_debug_type($value) . '::prepare() returned no prepared statement.');
    }

    private static function dialect(string $label): Dialect
    {
        return match ($label) {
            'default' => new DefaultDialect(),
            'MariaDB' => new MariaDbDialect(),
            'PostgreSQL' => new PostgresDialect(),
            'SQLite' => new SqliteDialect(),
            default => throw new LogicException('No dialect is labeled ' . $label . '.'),
        };
    }

    private static function export(mixed $value): string
    {
        return match (true) {
            is_array($value) => self::exportArray($value),
            is_string($value) => "'" . addcslashes($value, "'\\") . "'",
            is_float($value) => var_export($value, true),
            is_int($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            $value instanceof UnitEnum => self::shortName($value) . '::' . $value->name,
            is_object($value) => self::shortName($value),
            default => get_debug_type($value),
        };
    }

    /** @param array<mixed> $values */
    private static function exportArray(array $values): string
    {
        $items = [];

        foreach ($values as $key => $value) {
            $items[] = array_is_list($values) ? self::export($value) : self::export($key) . ' => ' . self::export($value);
        }

        return '[' . implode(', ', $items) . ']';
    }

    private static function thrown(Throwable $thrown): string
    {
        return self::shortName($thrown) . ': ' . $thrown->getMessage();
    }

    private static function shortName(object $object): string
    {
        return new ReflectionClass($object)->getShortName();
    }
}
