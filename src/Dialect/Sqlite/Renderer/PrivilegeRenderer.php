<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Sqlite\Renderer;

use Rak200\SqlBuilder\Ddl\PrivilegeStatement;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\PrivilegeRenderer as BasePrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * SQLite GRANT and REVOKE renderer, which always refuses.
 *
 * SQLite has no users: whoever may read or write its file may read or write the database.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class PrivilegeRenderer extends BasePrivilegeRenderer
{
    /** Refuse the statement, which SQLite does not implement. */
    protected function check(PrivilegeStatement $component): void
    {
        throw new UnsupportedFeatureException("SQLite has no users, so no privileges; its file's permissions say who opens a database.");
    }
}
