<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * Takes privileges back from users, on a table or a view, some of its columns, or a schema's tables.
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

    /** Render this REVOKE with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderRevoke($this);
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
