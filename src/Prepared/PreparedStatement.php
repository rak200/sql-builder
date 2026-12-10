<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Prepared;

use InvalidArgumentException;

/**
 * Result of preparing a statement for parameter binding.
 *
 * Pairs the rendered SQL, whose every placeholder is a positional `?`, with the values for those
 * placeholders in order, ready for {@see \PDO::prepare()} and {@see \PDOStatement::execute()} on
 * any engine and in either prepare mode.
 *
 * A key declared with `Expr::param()` may stand in several placeholders, each with an entry of its
 * own. {@see bind()} changes every one of them at once, so a statement can run again with new values
 * without being rendered again. The values are read-only from outside, because assigning one entry
 * directly would leave the other placeholders of its key behind.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class PreparedStatement
{
    /**
     * Pair rendered SQL with the values to bind to its placeholders.
     *
     * @param string                                 $sql        the rendered SQL, its placeholders all `?`
     * @param array<int, mixed>                      $parameters one value per placeholder, in order
     * @param array<int|string, non-empty-list<int>> $positions  where each key's placeholders are in `$parameters`
     */
    public function __construct(
        /** The rendered SQL, placeholders included. */
        public readonly string $sql,
        /**
         * One value per placeholder, in order, to hand to `PDOStatement::execute()`; changed through `bind()`.
         *
         * @var array<int, mixed>
         */
        public private(set) array $parameters = [],
        /**
         * Where each key's placeholders are in the parameters, by key.
         *
         * @var array<int|string, non-empty-list<int>>
         */
        public readonly array $positions = []
    ) {}

    /**
     * Bind a value to every placeholder a key stands in.
     *
     * @param int|string $key   the key given to `Expr::param()`
     * @param mixed      $value the value every placeholder of the key binds from now on
     *
     * @return static this statement, with its values changed
     *
     * @throws InvalidArgumentException when no placeholder carries the key, or the value is an array,
     *                                  which no placeholder can carry
     */
    public function bind(int|string $key, mixed $value): static
    {
        if (!array_key_exists($key, $this->positions)) {
            throw new InvalidArgumentException(sprintf('No placeholder carries the key %s.', var_export($key, true)));
        }

        if (is_array($value)) {
            throw new InvalidArgumentException('An array cannot be bound to one placeholder.');
        }

        foreach ($this->positions[$key] as $position) {
            $this->parameters[$position] = $value;
        }

        return $this;
    }
}
