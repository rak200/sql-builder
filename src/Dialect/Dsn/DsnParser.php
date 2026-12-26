<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Dsn;

use InvalidArgumentException;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;

/**
 * Parses PDO-style DSN strings to {@see Dialect} instances.
 *
 * Recognised schemes:
 * - `mariadb://...`, `mysql://...` → {@see MariaDbDialect}
 * - `postgres://...`, `pgsql://...`, `postgresql://...` → {@see PostgresDialect}
 * - `sqlite:...`, `sqlite3:...` → {@see SqliteDialect}
 *
 * The `version` query-string parameter becomes the dialect's version, which
 * refuses one before the oldest it renders for.
 *
 * An unknown scheme falls back to {@see DefaultDialect}, and a version that
 * does not start with a digit to none, rather than throwing.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class DsnParser
{
    /**
     * Parse a DSN string and return the matching {@see Dialect}.
     *
     * @param string $dsn The DSN string (e.g. `mariadb://h/db?version=13.0`).
     *
     * @throws InvalidArgumentException for a version before the oldest one the dialect renders for
     */
    public static function parse(string $dsn): Dialect
    {
        return self::resolve(self::extractScheme($dsn), self::extractVersion($dsn));
    }

    /**
     * Resolve the dialect for a scheme or a PDO driver's name, at a version.
     *
     * @param string  $scheme  a DSN's scheme or a driver's name in lower case, such as `mariadb` or `pgsql`
     * @param ?string $version the engine's version, as {@see Dialect::__construct()} takes it; one that does
     *                         not start with a digit counts as none
     *
     * @throws InvalidArgumentException for a version before the oldest one the dialect renders for
     */
    public static function resolve(string $scheme, ?string $version): Dialect
    {
        $version = preg_match('/^\d/', $version ?? '') === 1 ? $version : null;

        return match ($scheme) {
            'mariadb', 'mysql' => new MariaDbDialect($version),
            'postgres', 'pgsql', 'postgresql' => new PostgresDialect($version),
            'sqlite', 'sqlite3' => new SqliteDialect($version),
            default => new DefaultDialect(),
        };
    }

    private static function extractScheme(string $dsn): string
    {
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+\-]*):/', $dsn, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return '';
    }

    private static function extractVersion(string $dsn): ?string
    {
        $queryStart = strpos($dsn, '?');
        if ($queryStart === false) {
            return null;
        }

        parse_str(substr($dsn, $queryStart + 1), $params);
        $version = $params['version'] ?? null;

        return is_string($version) ? $version : null;
    }
}
