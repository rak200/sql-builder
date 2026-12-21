<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres;

use InvalidArgumentException;

/**
 * PostgreSQL 15+ dialect.
 *
 * A preset of {@see PostgresDialect} for 15, the release that brought `MERGE` and `NULLS [NOT]
 * DISTINCT` on UNIQUE constraints, or for a later version it is given. What it renders is read from
 * the version, as on its parent: from 15, both of those, and not yet `RETURNING` on MERGE, which
 * arrived in 17.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class Postgres15Dialect extends PostgresDialect
{
    /**
     * Take the version of PostgreSQL the dialect renders for, 15 when none is given.
     *
     * @param ?string $version the server's version, 15 or later, taken as {@see PostgresDialect} takes it
     *
     * @throws InvalidArgumentException when the version is not one, or is before 15
     */
    public function __construct(?string $version = null)
    {
        parent::__construct($version ?? '15');

        if (!$this->versionAtLeast('15')) {
            throw new InvalidArgumentException("Postgres15Dialect renders for PostgreSQL 15 and later, and {$this->version} is before it; give PostgresDialect the version instead.");
        }
    }
}
