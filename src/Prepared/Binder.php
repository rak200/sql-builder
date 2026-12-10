<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Prepared;

use InvalidArgumentException;

/**
 * Parameter binder, the one every dialect here uses.
 *
 * Every placeholder it emits is a positional `?` with an entry of its own in the values list, for
 * an anonymous value, an integer key and a named key alike. A key that appears more than once gets
 * one `?` per appearance, each carrying the value the key was first bound with, and
 * {@see positions()} records where each key landed, which is what lets
 * {@see PreparedStatement::bind()} rebind all of them at once.
 *
 * `?` is the one placeholder every supported engine binds in either prepare mode. A named
 * placeholder used twice fails on MariaDB under native prepares, and named and positional
 * placeholders in one statement fail on MariaDB and PostgreSQL and bind the wrong values on
 * SQLite, so the reuse of a key happens here rather than in the SQL.
 *
 * An array is refused, as `quoteValue()` refuses it inline: no placeholder can carry a list, and
 * PDO would bind the string `Array`. A list belongs on the right of `IN`, which renders one
 * placeholder per item.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class Binder
{
    /** @var list<mixed> One value per placeholder, in the order the placeholders appear. */
    protected array $values = [];

    /** @var array<int|string, non-empty-list<int>> The positions each key occupies in the values list. */
    protected array $positions = [];

    /**
     * Bind a value and return its placeholder, which is always `?`.
     *
     * - Null key → an anonymous value, in a position of its own.
     * - Int or string key → a position recorded under the key. The key's first appearance stores
     *   the value it is given, and each later appearance repeats that value.
     *
     * @param mixed           $value the value, kept on the key's first appearance
     * @param null|int|string $key   the key that rebinds it; null for an anonymous value
     *
     * @return string the placeholder to emit
     *
     * @throws InvalidArgumentException when the value is an array
     */
    public function bind(mixed $value, int|string|null $key = null): string
    {
        if (is_array($value)) {
            throw new InvalidArgumentException('An array cannot be bound to one placeholder; Expr::in() renders a list with one placeholder per item.');
        }

        if ($key !== null) {
            if (array_key_exists($key, $this->positions)) {
                $value = $this->values[$this->positions[$key][0]];
            }
            $this->positions[$key][] = count($this->values);
        }
        $this->values[] = $value;

        return '?';
    }

    /**
     * The accumulated values, one per placeholder, ready to hand to PDO.
     *
     * @return list<mixed>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * Where each key's placeholders are in {@see values()}.
     *
     * @return array<int|string, non-empty-list<int>>
     */
    public function positions(): array
    {
        return $this->positions;
    }
}
