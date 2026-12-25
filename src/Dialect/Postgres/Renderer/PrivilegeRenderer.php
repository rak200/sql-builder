<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Postgres\Renderer;

use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\Enum\PrivilegeTarget;
use Rak200\SqlBuilder\Ddl\PrivilegeStatement;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\PrivilegeRenderer as BasePrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * PostgreSQL GRANT and REVOKE renderer.
 *
 * Refuses MariaDB's privileges to change a table's definition, which on PostgreSQL are its owner's
 * alone, and a user's host, which PostgreSQL keeps in `pg_hba.conf` rather than in the user's name.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class PrivilegeRenderer extends BasePrivilegeRenderer
{
    /**
     * Refuse what PostgreSQL has no form of.
     *
     * @throws UnsupportedFeatureException for a privilege to define a table, and for a user's host
     */
    protected function check(PrivilegeStatement $component): void
    {
        parent::check($component);

        foreach ($component->privileges as $privilege) {
            $definition = match ($privilege) {
                Privilege::Alter, Privilege::Drop, Privilege::Index, Privilege::CreateView, Privilege::ShowView => true,
                Privilege::Create => $component->target !== PrivilegeTarget::Schema,
                default => false,
            };

            if ($definition) {
                throw new UnsupportedFeatureException("PostgreSQL has no {$privilege->value} privilege on a table: only its owner changes its definition.");
            }
        }

        foreach ($component->users as $user) {
            if ($user['host'] !== null) {
                throw new UnsupportedFeatureException("PostgreSQL has no host in a user's name; give {$user['name']} without one, and say in pg_hba.conf where it connects from.");
            }
        }
    }
}
