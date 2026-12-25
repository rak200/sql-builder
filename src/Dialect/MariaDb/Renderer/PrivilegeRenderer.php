<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\Enum\PrivilegeTarget;
use Rak200\SqlBuilder\Ddl\PrivilegeStatement;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\PrivilegeRenderer as BasePrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * MariaDB GRANT and REVOKE renderer.
 *
 * Every table of a schema is `schema.*` where {@see SchemaNames::Database} makes the schema a database.
 * MariaDB reads the database's name there as a pattern, so the `_`, the `%` and the `\` in it are
 * escaped: `my_app` unescaped opens a database called `myXapp` too.
 *
 * Refuses what is PostgreSQL's own: privileges on a schema itself or on its future tables alone,
 * `TRUNCATE`, and every privilege on some columns.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class PrivilegeRenderer extends BasePrivilegeRenderer
{
    /**
     * Refuse what MariaDB has no form of.
     *
     * @throws UnsupportedFeatureException for a schema's future tables, for a schema itself, for every
     *                                     table of a schema that is a prefix, for `TRUNCATE`, and for
     *                                     `ALL PRIVILEGES` on columns
     */
    protected function check(PrivilegeStatement $component): void
    {
        parent::check($component);

        $refusal = match (true) {
            $component->target === PrivilegeTarget::FutureTables => 'MariaDB has no ALTER DEFAULT PRIVILEGES; privileges on every table of a database, from onAllTables(), cover the tables created in it later.',
            $component->target === PrivilegeTarget::Schema => 'MariaDB has no privileges on a schema itself; those on its tables need no other.',
            $component->target === PrivilegeTarget::AllTables && !$this->dialect->supports(Feature::AllTablesPrivileges) => "The schema {$component->name} is a prefix of its tables' names here, and MariaDB takes no pattern for a table; name each table with on(), or make a schema a database with SchemaNames::Database.",
            in_array(Privilege::Truncate, $component->privileges, true) => 'MariaDB has no TRUNCATE privilege; Privilege::Drop lets a user empty a table, and drop it.',
            $component->columns !== [] && in_array(Privilege::All, $component->privileges, true) => 'MariaDB takes no ALL PRIVILEGES on columns; name each privilege.',
            default => null,
        };

        if ($refusal !== null) {
            throw new UnsupportedFeatureException($refusal);
        }
    }

    /** `database.*` for every table, the database's name escaped as the pattern MariaDB reads it as. */
    protected function renderTarget(PrivilegeStatement $component): string
    {
        if ($component->target !== PrivilegeTarget::AllTables) {
            return parent::renderTarget($component);
        }

        return $this->dialect->quoteSingleIdentifier(Name::escape(addcslashes(Name::unescape($component->name), '\_%'))) . '.*';
    }
}
