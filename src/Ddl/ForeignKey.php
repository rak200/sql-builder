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
     * @param string                $name             name of the foreign key constraint
     * @param string[]              $columns          local column names
     * @param string                $referenceTable   referenced table name
     * @param string[]              $referenceColumns referenced column names
     * @param null|ForeignKeyAction $onDelete         action on delete
     * @param null|ForeignKeyAction $onUpdate         action on update
     */
    public function __construct(
        string $name,
        public private(set) array $columns = [],
        public private(set) string $referenceTable = '',
        public private(set) array $referenceColumns = [],
        public private(set) ?ForeignKeyAction $onDelete = null,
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
     * @param array<int, string> $columns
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

    public function __toString(): string
    {
        return Dialect::default()->renderForeignKey($this);
    }
}
