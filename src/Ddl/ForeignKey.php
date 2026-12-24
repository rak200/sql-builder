<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * DDL Foreign Key constraint builder.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class ForeignKey extends Constraint
{
    /**
     * Define a FOREIGN KEY with every attribute at once; {@see create()} is the fluent way in.
     *
     * @param string                $name             name of the foreign key constraint
     * @param string[]              $columns          local column names
     * @param string                $referenceTable   referenced table name
     * @param string[]              $referenceColumns referenced column names
     * @param null|ForeignKeyAction $onDelete         action on delete
     * @param null|ForeignKeyAction $onUpdate         action on update
     */
    public function __construct(
        string $name,
        /** The local columns, in order. */
        public private(set) array $columns = [],
        /** The referenced table. */
        public private(set) string $referenceTable = '',
        /** The referenced columns, in the order of the local ones. */
        public private(set) array $referenceColumns = [],
        /** What deleting a referenced row does, or null to leave it to the database. */
        public private(set) ?ForeignKeyAction $onDelete = null,
        /** What updating a referenced row does, or null to leave it to the database. */
        public private(set) ?ForeignKeyAction $onUpdate = null
    ) {
        parent::__construct($name);
    }

    /** Create a foreign key with the given constraint name. */
    public static function create(string $name): static
    {
        return new static($name);
    }

    /**
     * Set the local column list.
     *
     * @param array<int, string> $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = $columns;

        return $this;
    }

    /**
     * Set the referenced table and its column list.
     *
     * @param array<string> $columns
     */
    public function references(string $table, array $columns): static
    {
        $this->referenceTable = $table;
        $this->referenceColumns = $columns;

        return $this;
    }

    /** Set the action triggered when a referenced row is deleted. */
    public function onDelete(ForeignKeyAction $action): static
    {
        $this->onDelete = $action;

        return $this;
    }

    /** Set the action triggered when a referenced row is updated. */
    public function onUpdate(ForeignKeyAction $action): static
    {
        $this->onUpdate = $action;

        return $this;
    }

    /**
     * Have ALTER TABLE add the constraint `NOT VALID`, without checking the rows the table holds. It
     * binds every row written from then on, and {@see Table::validateConstraint()} checks the others
     * later, while the table takes writes. Adding it with the check, PostgreSQL holds back the writes
     * to the table, and to the one referenced, until it has read every row.
     *
     * PostgreSQL has it, and the MariaDB and SQLite dialects refuse it. CREATE TABLE ignores it on
     * every dialect, as a new table holds no row to check.
     */
    public function notValid(bool $notValid = true): static
    {
        $this->notValid = $notValid;

        return $this;
    }

    /** Render this constraint in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderForeignKey($this);
    }
}
