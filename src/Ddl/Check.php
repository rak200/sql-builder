<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * DDL Check constraint builder.
 *
 * Supports both raw strings and expression objects as conditions.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @phpstan-consistent-constructor
 */
class Check extends Constraint
{
    /**
     * Define a CHECK constraint, named or not.
     *
     * @param string                     $name      name of the check constraint
     * @param ExpressionInterface|string $condition the check condition
     */
    public function __construct(
        string $name = '',
        /** The condition the constraint enforces, as SQL or as an expression. */
        public private(set) ExpressionInterface|string $condition = ''
    ) {
        parent::__construct($name);
    }

    /** Create a CHECK constraint with an optional name. */
    public static function create(?string $name = null): static
    {
        return new static($name ?? '');
    }

    /** Set the boolean condition the constraint enforces. */
    public function condition(ExpressionInterface|string $condition): static
    {
        $this->condition = $condition;

        return $this;
    }

    /** Render this constraint in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderCheck($this);
    }
}
