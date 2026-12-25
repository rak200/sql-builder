<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\Renderer\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\Enum\PrivilegeTarget;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\PrivilegeStatement;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\ComponentRenderer;

/**
 * Renders a {@see Grant} and a {@see Revoke}, and either on a schema's future tables as `ALTER DEFAULT PRIVILEGES`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class PrivilegeRenderer implements ComponentRenderer
{
    /** Bind the renderer to the dialect it renders for. */
    public function __construct(protected Dialect $dialect) {}

    /** Render a GRANT statement. */
    public function renderGrant(Grant $component): string
    {
        return $this->renderStatement($component, 'GRANT', 'TO');
    }

    /** Render a REVOKE statement. */
    public function renderRevoke(Revoke $component): string
    {
        return $this->renderStatement($component, 'REVOKE', 'FROM');
    }

    /**
     * Refuse what the statement lacks, and what no engine takes; a dialect adds what its own does not.
     *
     * @throws InvalidArgumentException for a statement with no users, for columns of anything but one
     *                                  table or with a privilege no column has, and for a privilege
     *                                  that is not one of what it is on
     */
    protected function check(PrivilegeStatement $component): void
    {
        if ($component->users === []) {
            throw new InvalidArgumentException('A GRANT needs its users, from to(), and a REVOKE from from().');
        }

        if ($component->columns !== [] && $component->target !== PrivilegeTarget::Table) {
            throw new InvalidArgumentException('Privileges on columns are on those of one table; name it with on().');
        }

        $onSchema = $component->target === PrivilegeTarget::Schema;

        foreach ($component->privileges as $privilege) {
            $fits = match ($privilege) {
                Privilege::All => true,
                Privilege::Usage => $onSchema,
                Privilege::Create => $component->columns === [],
                Privilege::Select, Privilege::Insert, Privilege::Update, Privilege::References => !$onSchema,
                default => !$onSchema && $component->columns === [],
            };

            if (!$fits) {
                $what = match (true) {
                    $onSchema => 'a schema',
                    $component->columns !== [] => 'columns',
                    default => 'a table',
                };

                throw new InvalidArgumentException("{$privilege->value} is not a privilege on {$what}.");
            }
        }
    }

    /**
     * What the privileges are on, as the statement names it after `ON`.
     *
     * @throws InvalidArgumentException where the statement does not say what they are on
     */
    protected function renderTarget(PrivilegeStatement $component): string
    {
        return match ($component->target) {
            PrivilegeTarget::Table => $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name)),
            PrivilegeTarget::AllTables => 'ALL TABLES IN SCHEMA ' . $this->dialect->quoteIdentifier($component->name),
            PrivilegeTarget::FutureTables => 'TABLES',
            PrivilegeTarget::Schema => 'SCHEMA ' . $this->dialect->quoteIdentifier($component->name),
            null => throw new InvalidArgumentException('Privileges are on something; name it with on(), onAllTables(), onFutureTables() or onSchema().'),
        };
    }

    private function renderStatement(PrivilegeStatement $component, string $verb, string $preposition): string
    {
        $this->check($component);

        $columns = $component->columns === [] ? '' : ' (' . implode(', ', array_map($this->dialect->quoteIdentifier(...), $component->columns)) . ')';
        $privileges = array_map(static fn (Privilege $privilege): string => $privilege->value . $columns, $component->privileges);
        $users = array_map(
            fn (array $user): string => $this->dialect->quoteSingleIdentifier($user['name'])
                . ($user['host'] === null ? '' : '@' . $this->dialect->quoteSingleIdentifier($user['host'])),
            $component->users
        );
        $sql = sprintf('%s %s ON %s %s %s', $verb, implode(', ', $privileges), $this->renderTarget($component), $preposition, implode(', ', $users));

        if ($component->target !== PrivilegeTarget::FutureTables) {
            return $sql;
        }

        $creator = $component->createdBy === null ? '' : ' FOR ROLE ' . $this->dialect->quoteSingleIdentifier($component->createdBy);

        return "ALTER DEFAULT PRIVILEGES{$creator} IN SCHEMA {$this->dialect->quoteIdentifier($component->name)} {$sql}";
    }
}
