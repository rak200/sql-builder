<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Prepared;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * Result of preparing a statement for parameter binding.
 *
 * Pairs the rendered SQL, whose every placeholder is a positional `?`, with the values for those
 * placeholders in order, ready for {@see PDO::prepare()} on any engine and in either prepare mode.
 * {@see bindTo()} binds each value with its type, which `PDOStatement::execute($parameters)` cannot:
 * it sends every value as a string, and `false` arrives as `''`.
 *
 * Every value is one PDO can bind: null, a bool, an int, a float or a string. The dialect the
 * statement was prepared for converts any other value it was given, through
 * {@see Dialect::parameterValue()}, and refuses one it cannot convert.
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
     * One value per placeholder, in order; changed through `bind()`.
     *
     * @var array<int, null|bool|float|int|string>
     */
    public private(set) array $parameters;

    /** The dialect that converts each value, the one the statement was prepared for. */
    private readonly Dialect $dialect;

    /**
     * Pair rendered SQL with the values to bind to its placeholders.
     *
     * @param string                                 $sql        the rendered SQL, its placeholders all `?`
     * @param array<int, mixed>                      $parameters one value per placeholder, in order
     * @param array<int|string, non-empty-list<int>> $positions  where each key's placeholders are in `$parameters`
     * @param null|Dialect                           $dialect    the dialect the statement was prepared
     *                                                           for, which converts each value; the
     *                                                           default dialect when none is given
     *
     * @throws InvalidArgumentException when a value is one the dialect cannot convert
     */
    public function __construct(
        /** The rendered SQL, placeholders included. */
        public readonly string $sql,
        array $parameters = [],
        /**
         * Where each key's placeholders are in the parameters, by key.
         *
         * @var array<int|string, non-empty-list<int>>
         */
        public readonly array $positions = [],
        ?Dialect $dialect = null,
    ) {
        $this->dialect = $dialect ?? Dialect::default();
        $this->parameters = array_map($this->dialect->parameterValue(...), $parameters);
    }

    /**
     * Bind a value to every placeholder a key stands in.
     *
     * @param int|string $key   the key given to `Expr::param()`
     * @param mixed      $value the value every placeholder of the key binds from now on, converted
     *                          as the statement's dialect converts every value
     *
     * @return static this statement, with its values changed
     *
     * @throws InvalidArgumentException when no placeholder carries the key, or the value is one the
     *                                  dialect cannot convert, such as an array
     */
    public function bind(int|string $key, mixed $value): static
    {
        if (!array_key_exists($key, $this->positions)) {
            throw new InvalidArgumentException(sprintf('No placeholder carries the key %s.', var_export($key, true)));
        }

        $value = $this->dialect->parameterValue($value);

        foreach ($this->positions[$key] as $position) {
            $this->parameters[$position] = $value;
        }

        return $this;
    }

    /**
     * The PDO type of each value, in order: `PDO::PARAM_INT` for an int, `PDO::PARAM_BOOL` for a
     * bool, `PDO::PARAM_NULL` for null, and `PDO::PARAM_STR` for a string and for a float, which PDO
     * has no type of its own for.
     *
     * @return list<int>
     */
    public function types(): array
    {
        return array_values(array_map(static fn (bool|float|int|string|null $value): int => match (true) {
            is_int($value) => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        }, $this->parameters));
    }

    /**
     * Bind every value to a statement PDO prepared from {@see $sql}, each with its type from
     * {@see types()}, so that it runs with `execute()` and no arguments.
     *
     * @param PDOStatement $statement the statement `PDO::prepare($this->sql)` returned
     *
     * @return PDOStatement the statement given, its values bound
     */
    public function bindTo(PDOStatement $statement): PDOStatement
    {
        $types = $this->types();

        foreach (array_values($this->parameters) as $index => $value) {
            $statement->bindValue($index + 1, $value, $types[$index]);
        }

        return $statement;
    }
}
