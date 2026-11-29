<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Reference;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * A simple unqualified SQL identifier for use in USING clauses.
 *
 * Only accepts plain column names without a table qualifier (no dots).
 * Use in JOIN ... USING (...) where SQL requires bare column names.
 * For table-qualified references use {@see Column}; for projection columns
 * with aliases use {@see \Rak200\SqlBuilder\Common\Expression\Column}.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Identifier implements ExpressionInterface
{
    /**
     * Name a bare column, the only form a USING list accepts.
     *
     * @param string $name unqualified column name
     *
     * @throws InvalidArgumentException if the name contains a dot (table qualifier)
     */
    public function __construct(
        /** The column name, unqualified. */
        public readonly string $name
    ) {
        if (preg_match('/[^a-zA-Z0-9_]/', $name)) {
            throw new InvalidArgumentException("USING column must be unqualified: '{$name}'");
        }
    }

    /** Render this identifier with a specific dialect. */
    public function toSql(Dialect $dialect): string
    {
        return $dialect->renderSimpleIdentifier($this);
    }

    /** Render this identifier in the default dialect. */
    public function __toString(): string
    {
        return Dialect::default()->renderSimpleIdentifier($this);
    }
}
