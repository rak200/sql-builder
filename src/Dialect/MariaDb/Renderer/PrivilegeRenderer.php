<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\Enum\PrivilegeTarget;
use Rak200\SqlBuilder\Ddl\PrivilegeStatement;
use Rak200\SqlBuilder\Ddl\Revoke;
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
 * A user has one grant option for a whole table, or a whole database, beside the privileges rather than
 * on each: a REVOKE takes it as one more of them, and leaves it otherwise. `ALL PRIVILEGES` takes no
 * other beside it, so with the option it is two statements.
 *
 * Refuses what is PostgreSQL's own: privileges on a schema itself, on its future tables alone or on its
 * sequences, `TRUNCATE`, every privilege on some columns, the grant option of some privileges alone, and
 * `CASCADE`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class PrivilegeRenderer extends BasePrivilegeRenderer
{
    /**
     * Every privilege and the grant option in a REVOKE each, as MariaDB has no single one for both. The
     * option goes first: where the user has none, MariaDB finds nothing to take it from once the
     * privileges are gone, and fails.
     */
    public function renderRevokeStatements(Revoke $component): array
    {
        if (!self::takesAllAndTheOption($component)) {
            return parent::renderRevokeStatements($component);
        }

        return [$this->renderRevoke((clone $component)->grantOptionOnly()), $this->renderRevoke((clone $component)->withGrantOption(false))];
    }

    /**
     * Refuse what MariaDB has no form of.
     *
     * A sequence is refused first, whatever the privileges, as they are a table's there.
     *
     * @throws UnsupportedFeatureException for a sequence, for a schema's future tables, for a schema
     *                                     itself, for every table of a schema that is a prefix, for
     *                                     `TRUNCATE`, for `ALL PRIVILEGES` on columns, for the grant
     *                                     option of some privileges alone, for it beside `ALL
     *                                     PRIVILEGES`, and for `CASCADE`
     */
    protected function check(PrivilegeStatement $component): void
    {
        if ($component->target === PrivilegeTarget::Sequence) {
            throw new UnsupportedFeatureException('MariaDB grants on a sequence as on a table; name it with on(), where Privilege::Select and Privilege::Insert let a user take its next value.');
        }

        if ($component->target === PrivilegeTarget::AllSequences || $component->target === PrivilegeTarget::FutureSequences) {
            throw new UnsupportedFeatureException("MariaDB has no privileges on a schema's sequences alone; those on every table of a database, from onAllTables(), cover its sequences too.");
        }

        parent::check($component);

        $refusal = ($component instanceof Revoke ? self::refusedRevoke($component) : null) ?? match (true) {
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

    /** The privileges, with `GRANT OPTION` as one more where the REVOKE takes it too, or in their place where it takes it alone. */
    protected function renderRevoked(Revoke $component): string
    {
        if ($component->grantOptionOnly) {
            return 'GRANT OPTION';
        }

        return $this->renderPrivileges($component) . ($component->grantOption ? ', GRANT OPTION' : '');
    }

    /** `database.*` for every table, the database's name escaped as the pattern MariaDB reads it as. */
    protected function renderTarget(PrivilegeStatement $component): string
    {
        if ($component->target !== PrivilegeTarget::AllTables) {
            return parent::renderTarget($component);
        }

        return $this->dialect->quoteSingleIdentifier(Name::escape(addcslashes(Name::unescape($component->name), '\_%'))) . '.*';
    }

    /** What MariaDB has no form of in what a REVOKE takes, as a message, or null. */
    private static function refusedRevoke(Revoke $component): ?string
    {
        return match (true) {
            $component->cascade => 'MariaDB has no CASCADE on REVOKE, and whoever was passed a privilege keeps it; revoke it from each of them.',
            $component->grantOptionOnly && ($component->columns !== [] || $component->privileges !== [Privilege::All]) => 'MariaDB has one grant option for all that a user holds on a table; grantOptionOnly() takes it with Privilege::All, and no columns().',
            self::takesAllAndTheOption($component) => 'MariaDB takes ALL PRIVILEGES and the grant option in a REVOKE each; toStatements() gives the two.',
            default => null,
        };
    }

    /** Whether a REVOKE takes every privilege of a table and the grant option beside them. */
    private static function takesAllAndTheOption(Revoke $component): bool
    {
        return $component->grantOption && !$component->grantOptionOnly && $component->columns === [] && $component->privileges === [Privilege::All];
    }
}
