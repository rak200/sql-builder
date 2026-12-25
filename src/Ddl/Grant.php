<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * Gives users privileges on a table or a view, some of its columns, a sequence, or what a schema holds.
 *
 * ```php
 * echo Grant::create(Privilege::Select)->on('orders')->to('reports');
 * // GRANT SELECT ON `orders` TO `reports`
 * ```
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class Grant extends PrivilegeStatement
{
    /**
     * Give the privileges to a user, beside the ones already named.
     *
     * @param string  $user the user's or the role's name, one name whatever dots it has
     * @param ?string $host The host the user connects from, on MariaDB, where it is part of the
     *                      account. Null leaves it to MariaDB, which reads a user from any host.
     */
    public function to(string $user, ?string $host = null): static
    {
        return $this->user($user, $host);
    }

    /** Render this GRANT with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderGrant($this);
    }

    /**
     * The {@see Revoke} that takes the same privileges back, as a new statement; this one is left as it was.
     *
     * It takes one that a user held before the grant too, as a grant does not hold who had what, and the
     * grant option with them where {@see withGrantOption()} gave it. Where a user has passed one on,
     * PostgreSQL refuses it until it is given {@see Revoke::cascade()}, and MariaDB leaves it with whoever
     * got it.
     */
    public function reverse(): Revoke
    {
        return Revoke::like($this);
    }

    /** Render this GRANT in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderGrant($this);
    }
}
