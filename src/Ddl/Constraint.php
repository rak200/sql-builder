<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Ddl;

use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * Base class for DDL constraint builders.
 *
 * Provides the shared constraint name property and its fluent setter.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
abstract class Constraint implements ExpressionInterface
{
    /**
     * Name the constraint; an empty name leaves it unnamed.
     *
     * @param string $name constraint name (empty for unnamed constraints)
     */
    public function __construct(
        /** The constraint name, or an empty string for an unnamed constraint. */
        public private(set) string $name = ''
    ) {}

    /** Set or change the constraint name. */
    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * Render this constraint with a specific dialect.
     */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderExpression($this);
    }

    /** Render this constraint in the default dialect. */
    abstract public function __toString(): string;
}
