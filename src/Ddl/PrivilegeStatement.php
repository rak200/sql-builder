<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Common\SingleStatement;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\Enum\PrivilegeTarget;

/**
 * What a {@see Grant} and a {@see Revoke} share: the privileges, what they are on, and whose they are.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
abstract class PrivilegeStatement implements Reversible
{
    use SingleStatement;

    /**
     * The privileges, in the order given.
     *
     * @var non-empty-list<Privilege>
     */
    public private(set) array $privileges;

    /**
     * The columns the privileges are on, or none for the whole table.
     *
     * @var list<string>
     */
    public private(set) array $columns = [];

    /** What the privileges are on, or null until a method says. */
    public private(set) ?PrivilegeTarget $target = null;

    /** The name of the table, or of the schema, the privileges are on. */
    public private(set) string $name = '';

    /** The user whose future tables the privileges are on, or null for the user who runs the statement. */
    public private(set) ?string $createdBy = null;

    /**
     * The users, each with the host it connects from, or null where none is given.
     *
     * @var list<array{name: string, host: ?string}>
     */
    public private(set) array $users = [];

    /**
     * Take the privileges.
     *
     * @throws InvalidArgumentException for `Privilege::All` beside another, which it holds already
     */
    final public function __construct(Privilege $privilege, Privilege ...$more)
    {
        $this->privileges = [$privilege, ...array_values($more)];

        if (count($this->privileges) > 1 && in_array(Privilege::All, $this->privileges, true)) {
            throw new InvalidArgumentException('Privilege::All holds every other privilege; give it alone.');
        }
    }

    /**
     * Start a statement with one privilege or more.
     *
     * @throws InvalidArgumentException for `Privilege::All` beside another, which it holds already
     */
    public static function create(Privilege $privilege, Privilege ...$more): static
    {
        return new static($privilege, ...$more);
    }

    /**
     * Put the privileges on one table or view.
     *
     * @param string $table its name, as `schema.table` where it has a schema
     *
     * @throws InvalidArgumentException for a `*` in the name, which would reach every table, or every database
     */
    public function on(string $table): static
    {
        if (in_array('*', Name::parts($table), true)) {
            throw new InvalidArgumentException("on() takes one table, not '{$table}'; onAllTables() takes a schema, for every table in it.");
        }

        return $this->target(PrivilegeTarget::Table, $table);
    }

    /**
     * Put the privileges on every table and view of a schema.
     *
     * On PostgreSQL they are the ones the schema has as the statement runs, and
     * {@see onFutureTables()} covers the ones it comes to have. On MariaDB a schema is a database
     * where the dialect says so, and the privileges cover the tables created in it later too.
     *
     * @throws InvalidArgumentException for a schema's name of more than one part
     */
    public function onAllTables(string $schema): static
    {
        return $this->target(PrivilegeTarget::AllTables, self::schema($schema));
    }

    /**
     * Put the privileges on the tables and views that a user creates in a schema from now on, as
     * PostgreSQL's `ALTER DEFAULT PRIVILEGES` does.
     *
     * @param string  $schema    the schema they are created in
     * @param ?string $createdBy The user who creates them. PostgreSQL gives the privileges on that
     *                           user's tables alone, and null is the user who runs the statement.
     *
     * @throws InvalidArgumentException for a schema's name of more than one part
     */
    public function onFutureTables(string $schema, ?string $createdBy = null): static
    {
        $this->target(PrivilegeTarget::FutureTables, self::schema($schema));
        $this->createdBy = $createdBy;

        return $this;
    }

    /**
     * Put the privileges on a schema itself, not on what it holds: `Privilege::Usage`, `Create` or `All`.
     *
     * @throws InvalidArgumentException for a schema's name of more than one part
     */
    public function onSchema(string $schema): static
    {
        return $this->target(PrivilegeTarget::Schema, self::schema($schema));
    }

    /**
     * Narrow the privileges to some of the table's columns, each of them to them all.
     *
     * @param list<string> $columns the columns' names, which replace the ones given before
     */
    public function columns(array $columns): static
    {
        $this->columns = $columns;

        return $this;
    }

    /** Add a user, one name whatever dots it has, and the host it connects from on MariaDB. */
    protected function user(string $name, ?string $host): static
    {
        $this->users[] = ['name' => $name, 'host' => $host];

        return $this;
    }

    /** A statement of this class about the same privileges, on the same thing, of the same users. */
    protected static function like(self $statement): static
    {
        $like = new static(...$statement->privileges);
        $like->columns = $statement->columns;
        $like->target = $statement->target;
        $like->name = $statement->name;
        $like->createdBy = $statement->createdBy;
        $like->users = $statement->users;

        return $like;
    }

    private function target(PrivilegeTarget $target, string $name): static
    {
        $this->target = $target;
        $this->name = $name;
        $this->createdBy = null;

        return $this;
    }

    private static function schema(string $schema): string
    {
        if (Name::isQualified($schema)) {
            throw new InvalidArgumentException("A schema's name has one part, and '{$schema}' has more; a dot that is part of it is written \\.");
        }

        return $schema;
    }
}
