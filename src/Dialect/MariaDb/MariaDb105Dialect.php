<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb;

use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\UpdateRenderer;

/**
 * MariaDB 10.5+ dialect.
 *
 * Re-enables `RETURNING` on INSERT and DELETE, which MariaDB has accepted
 * since 10.5, with renderers that otherwise refuse what their
 * {@see MariaDbDialect} parents refuse. `RETURNING` on UPDATE stays refused:
 * MariaDB rejects it as a syntax error through 11.8, measured, and accepts it
 * by 13.1, so it belongs to a dialect for the release that introduced it.
 * Postgres-only multi-table forms (`UPDATE ... FROM`, `DELETE ... USING`)
 * remain rejected via the {@see MariaDbDialect} overrides for those clauses.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class MariaDb105Dialect extends MariaDbDialect
{
    protected function insertRenderer(): InsertRenderer
    {
        return $this->insertRenderer ??= new Renderer\InsertRenderer105($this);
    }

    protected function updateRenderer(): UpdateRenderer
    {
        return $this->updateRenderer ??= new Renderer\UpdateRenderer105($this);
    }

    protected function deleteRenderer(): DeleteRenderer
    {
        return $this->deleteRenderer ??= new Renderer\DeleteRenderer105($this);
    }
}
