<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb;

use InvalidArgumentException;

/**
 * MariaDB 10.5+ dialect.
 *
 * A preset of {@see MariaDbDialect} for 10.5, the release that brought `RETURNING` on INSERT, or for
 * a later version it is given. What it renders is read from the version, as on its parent: from
 * 10.5, `RETURNING` on INSERT and DELETE, and not yet on UPDATE, which arrived in 13.0, or an alias on
 * DELETE, which arrived in 11.6.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class MariaDb105Dialect extends MariaDbDialect
{
    /**
     * Take the version of MariaDB the dialect renders for, 10.5 when none is given, and what a schema is.
     *
     * @param ?string     $version The server's version, 10.5 or later, taken as {@see MariaDbDialect} takes it.
     * @param SchemaNames $schemas What the schema in `schema.table` is, as {@see MariaDbDialect} takes it.
     *
     * @throws InvalidArgumentException when the version is not one, or is before 10.5
     */
    public function __construct(?string $version = null, SchemaNames $schemas = SchemaNames::Prefix)
    {
        parent::__construct($version ?? '10.5', $schemas);

        if (!$this->versionAtLeast('10.5')) {
            throw new InvalidArgumentException("MariaDb105Dialect renders for MariaDB 10.5 and later, and {$this->version} is before it; give MariaDbDialect the version instead.");
        }
    }
}
