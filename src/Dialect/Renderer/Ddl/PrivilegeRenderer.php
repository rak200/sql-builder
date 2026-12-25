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
 * Renders a {@see Grant} and a {@see Revoke}, and either on what a schema comes to have as `ALTER DEFAULT PRIVILEGES`.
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
        $this->check($component);

        return $this->renderStatement($component, "GRANT {$this->renderPrivileges($component)}", 'TO') . ($component->grantOption ? ' WITH GRANT OPTION' : '');
    }

    /** Render a REVOKE statement. */
    public function renderRevoke(Revoke $component): string
    {
        $this->check($component);

        return $this->renderStatement($component, "REVOKE {$this->renderRevoked($component)}", 'FROM') . ($component->cascade ? ' CASCADE' : '');
    }

    /**
     * Render the statements a REVOKE takes, in the order they run: one, which a dialect overrides where
     * its engine takes it only as several.
     *
     * @return list<string>
     */
    public function renderRevokeStatements(Revoke $component): array
    {
        return [$this->renderRevoke($component)];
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

        [$what, $fitting] = match (true) {
            $component->target === PrivilegeTarget::Schema => ['a schema', [Privilege::Usage, Privilege::Create]],
            $component->target === PrivilegeTarget::Sequence,
            $component->target === PrivilegeTarget::AllSequences,
            $component->target === PrivilegeTarget::FutureSequences => ['a sequence', [Privilege::Usage, Privilege::Select, Privilege::Update]],
            $component->columns !== [] => ['columns', [Privilege::Select, Privilege::Insert, Privilege::Update, Privilege::References]],
            default => ['a table', array_filter(Privilege::cases(), static fn (Privilege $privilege): bool => $privilege !== Privilege::Usage)],
        };

        foreach ($component->privileges as $privilege) {
            if ($privilege !== Privilege::All && !in_array($privilege, $fitting, true)) {
                throw new InvalidArgumentException("{$privilege->value} is not a privilege on {$what}.");
            }
        }
    }

    /** The privileges, each on the columns the statement names. */
    protected function renderPrivileges(PrivilegeStatement $component): string
    {
        $columns = $component->columns === [] ? '' : ' (' . implode(', ', array_map($this->dialect->quoteIdentifier(...), $component->columns)) . ')';

        return implode(', ', array_map(static fn (Privilege $privilege): string => $privilege->value . $columns, $component->privileges));
    }

    /**
     * What a REVOKE takes: the privileges, or `GRANT OPTION FOR` them. The option goes with a privilege
     * that is taken, so one that takes both reads as one that takes the privileges.
     */
    protected function renderRevoked(Revoke $component): string
    {
        return ($component->grantOptionOnly ? 'GRANT OPTION FOR ' : '') . $this->renderPrivileges($component);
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
            PrivilegeTarget::Sequence => 'SEQUENCE ' . $this->dialect->quoteIdentifier($this->dialect->resolveTableName($component->name)),
            PrivilegeTarget::AllSequences => 'ALL SEQUENCES IN SCHEMA ' . $this->dialect->quoteIdentifier($component->name),
            PrivilegeTarget::FutureSequences => 'SEQUENCES',
            PrivilegeTarget::Schema => 'SCHEMA ' . $this->dialect->quoteIdentifier($component->name),
            null => throw new InvalidArgumentException('Privileges are on something; name it with on(), onAllTables(), onFutureTables(), onSequence(), onAllSequences(), onFutureSequences() or onSchema().'),
        };
    }

    /** What is given or taken, what it is on, and whose it is, for the objects there are or for those a schema comes to have. */
    private function renderStatement(PrivilegeStatement $component, string $what, string $preposition): string
    {
        $users = array_map(
            fn (array $user): string => $this->dialect->quoteSingleIdentifier($user['name'])
                . ($user['host'] === null ? '' : '@' . $this->dialect->quoteSingleIdentifier($user['host'])),
            $component->users
        );
        $sql = sprintf('%s ON %s %s %s', $what, $this->renderTarget($component), $preposition, implode(', ', $users));

        if (!in_array($component->target, [PrivilegeTarget::FutureTables, PrivilegeTarget::FutureSequences], true)) {
            return $sql;
        }

        $creator = $component->createdBy === null ? '' : ' FOR ROLE ' . $this->dialect->quoteSingleIdentifier($component->createdBy);

        return "ALTER DEFAULT PRIVILEGES{$creator} IN SCHEMA {$this->dialect->quoteIdentifier($component->name)} {$sql}";
    }
}
