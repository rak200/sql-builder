<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * DDL Primary Key constraint builder.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class PrimaryKey extends Constraint
{
    /**
     * Define a PRIMARY KEY over columns, named or not.
     *
     * @param string   $name    name of the primary key constraint
     * @param string[] $columns column names that form the primary key
     */
    public function __construct(
        string $name = '',
        /** The key columns, in order. */
        public private(set) array $columns = []
    ) {
        parent::__construct($name);
    }

    /** Create a primary key constraint with an optional name. */
    public static function create(?string $name = null): static
    {
        return new static($name ?? '');
    }

    /**
     * Set the columns that form the primary key (single column or composite).
     *
     * @param array<int, string> $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = $columns;

        return $this;
    }

    /** Render this constraint in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderPrimaryKey($this);
    }
}
