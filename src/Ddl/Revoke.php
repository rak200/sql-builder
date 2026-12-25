<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * Takes privileges back from users, on a table or a view, some of its columns, a sequence, or what a schema holds.
 *
 * ```php
 * echo Revoke::create(Privilege::Select)->on('orders')->from('reports');
 * // REVOKE SELECT ON `orders` FROM `reports`
 * ```
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class Revoke extends PrivilegeStatement
{
    /** Whether the REVOKE takes the grant option alone, and leaves the users the privileges. */
    public private(set) bool $grantOptionOnly = false;

    /** Whether the REVOKE carries `CASCADE`. */
    public private(set) bool $cascade = false;

    /**
     * Take the privileges from a user, beside the ones already named.
     *
     * @param string  $user the user's or the role's name, one name whatever dots it has
     * @param ?string $host The host the user connects from, on MariaDB, where it is part of the
     *                      account. Null leaves it to MariaDB, which reads a user from any host.
     */
    public function from(string $user, ?string $host = null): static
    {
        return $this->user($user, $host);
    }

    /**
     * Take back only what lets the users pass the privileges on, `GRANT OPTION FOR`, and leave them the
     * privileges.
     *
     * MariaDB has one grant option for all that a user holds on a table, so its dialect takes this with
     * `Privilege::All` and no {@see columns()}, and refuses the rest.
     */
    public function grantOptionOnly(bool $grantOptionOnly = true): static
    {
        $this->grantOptionOnly = $grantOptionOnly;

        return $this;
    }

    /**
     * Take the privileges from everyone the users passed them on to as well, `CASCADE`.
     *
     * PostgreSQL refuses a REVOKE without it where a user passed one of them on. MariaDB has no such
     * form, and those who were passed a privilege keep it, so its dialect refuses this.
     */
    public function cascade(): static
    {
        $this->cascade = true;

        return $this;
    }

    /** Render this REVOKE with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderRevoke($this);
    }

    /**
     * Render the statements that run this on a dialect: one, but on MariaDB for `Privilege::All` with
     * {@see withGrantOption()}, which it takes in a REVOKE each.
     *
     * @return list<string>
     */
    public function toStatements(Dialect $dialect): array
    {
        return $dialect->renderRevokeStatements($this);
    }

    /**
     * Refuse, as undoing a REVOKE could give access that nobody had: it does not hold which of the
     * privileges the users held.
     *
     * @throws IrreversibleException always
     */
    public function reverse(): never
    {
        throw new IrreversibleException('REVOKE does not hold which of its privileges the users had, so it cannot be reversed; give back what they should have with a Grant.');
    }

    /** Render this REVOKE in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderRevoke($this);
    }
}
