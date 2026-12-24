<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dml;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Enum\Lock\Strength;
use Rak200\SqlBuilder\Common\Enum\Lock\WaitPolicy;
use Rak200\SqlBuilder\Common\Name;

/**
 * The locking clause of a SELECT, from `Select::forUpdate()` or `Select::forShare()`: the lock each
 * row takes, the tables whose rows take it, and what the statement does about a row another
 * transaction holds.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Lock
{
    /**
     * The tables whose rows are locked, as the FROM clause names them; every table when empty.
     *
     * @var list<string>
     */
    public readonly array $tables;

    /**
     * Lock the rows of a SELECT.
     *
     * @param Strength      $strength the lock each row takes
     * @param array<string> $tables   the tables whose rows are locked, each as the FROM clause
     *                                names it: by its alias where it has one, and without a
     *                                schema; every table when none is given
     * @param WaitPolicy    $wait     what the statement does about a row another transaction holds
     *
     * @throws InvalidArgumentException when a table is empty or carries a schema
     */
    public function __construct(
        /** The lock each row takes. */
        public readonly Strength $strength,
        array $tables = [],
        /** What the statement does about a row another transaction holds. */
        public readonly WaitPolicy $wait = WaitPolicy::Block,
    ) {
        foreach ($tables as $table) {
            if ($table === '' || Name::isQualified($table)) {
                throw new InvalidArgumentException("A lock names each table as the FROM clause does, by its alias where it has one and without a schema, and \"{$table}\" is not such a name.");
            }
        }

        $this->tables = array_values($tables);
    }

    /** The same lock, doing what is given about a row another transaction holds. */
    public function waiting(WaitPolicy $wait): self
    {
        return new self($this->strength, $this->tables, $wait);
    }
}
