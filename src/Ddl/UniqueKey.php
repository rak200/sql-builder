<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * DDL Unique constraint builder.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class UniqueKey extends Constraint
{
    /**
     * Tri-state NULLS DISTINCT modifier (null = unspecified, true = DISTINCT, false = NOT DISTINCT).
     */
    public private(set) ?bool $nullsDistinct = null;

    /**
     * Define a UNIQUE constraint over columns, named or not.
     *
     * @param string   $name    name of the unique constraint
     * @param string[] $columns column names that must be unique
     */
    public function __construct(
        string $name = '',
        /** The key columns, in order. */
        public private(set) array $columns = []
    ) {
        parent::__construct($name);
    }

    /** Create a unique constraint with an optional name. */
    public static function create(?string $name = null): static
    {
        return new static($name ?? '');
    }

    /**
     * Set the columns that must hold a distinct combined value.
     *
     * @param array<int, string> $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = $columns;

        return $this;
    }

    /**
     * Emit `NULLS DISTINCT` (Postgres 15+ default — multiple NULLs are distinct).
     */
    public function nullsDistinct(): static
    {
        $this->nullsDistinct = true;

        return $this;
    }

    /**
     * Emit `NULLS NOT DISTINCT` — Postgres 15+ allows at most one NULL.
     */
    public function nullsNotDistinct(): static
    {
        $this->nullsDistinct = false;

        return $this;
    }

    /** Render this constraint in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderUniqueKey($this);
    }
}
