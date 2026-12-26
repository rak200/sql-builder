<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Prepared;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use PDO;
use PDOStatement;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * Result of preparing a statement for parameter binding.
 *
 * Pairs the rendered SQL, whose every placeholder is a positional `?`, with the values for those
 * placeholders in order, ready for {@see PDO::prepare()} on any engine and in either prepare mode.
 * {@see bindTo()} binds each value with its type, which `PDOStatement::execute($parameters)` cannot:
 * it sends every value as a string, where `false` arrives as `''` and a float is rounded.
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
 * {@see toDebugSql()} writes each current value into the SQL for a reader, and the statement encodes
 * to JSON as the SQL and its values apart, which is the record of what PDO was sent.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class PreparedStatement implements JsonSerializable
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
     * @param list<int>                              $offsets    where each placeholder's `?` sits in
     *                                                           `$sql`, in bytes, one per value, as
     *                                                           the binder records them; none when
     *                                                           they are not known
     * @param list<int>                              $escapes    where each `??` the binder wrote for a
     *                                                           literal question mark sits in `$sql`
     * @param array<int|string, int|string>          $uuids      the keys whose value goes in
     *                                                           `Expr::uuid()`, which the dialect
     *                                                           checks, each indexed by itself
     *
     * @throws InvalidArgumentException when a value is one the dialect cannot convert, or one in
     *                                  `Expr::uuid()` that it refuses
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
        private readonly array $offsets = [],
        private readonly array $escapes = [],
        private readonly array $uuids = [],
    ) {
        $this->dialect = $dialect ?? Dialect::default();
        $this->parameters = array_map($this->dialect->parameterValue(...), $parameters);

        // Every placeholder of a key carries one value, so the first stands for them all.
        foreach (array_intersect_key($positions, $uuids) as [$first]) {
            $this->dialect->checkUuid($this->parameters[$first]);
        }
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
     *                                  dialect cannot convert, such as an array, or refuses in
     *                                  `Expr::uuid()`; the statement keeps the value it had
     */
    public function bind(int|string $key, mixed $value): static
    {
        if (!array_key_exists($key, $this->positions)) {
            throw new InvalidArgumentException(sprintf('No placeholder carries the key %s.', var_export($key, true)));
        }

        $value = $this->dialect->parameterValue($value);

        if (isset($this->uuids[$key])) {
            $this->dialect->checkUuid($value);
        }

        foreach ($this->positions[$key] as $position) {
            $this->parameters[$position] = $value;
        }

        return $this;
    }

    /**
     * The SQL with each placeholder replaced by its current value, written as the statement's
     * dialect writes a value inline, and each `??` PDO reads as a literal question mark written as
     * one: SQL to read, or to paste into a console.
     *
     * It is not the statement that runs, which reaches the engine as the SQL and its values apart,
     * and it holds every value, request data included. {@see jsonSerialize()} gives the record of
     * what PDO is sent.
     *
     * @throws LogicException when the statement has values and does not know where their
     *                        placeholders sit, as one made directly without their offsets does
     *                        not, nor one prepared through a binder that writes its own `?`; or
     *                        when an offset it was made with misses the `?` or `??` it names
     */
    public function toDebugSql(): string
    {
        if (count($this->offsets) !== count($this->parameters)) {
            throw new LogicException(sprintf(
                'The statement knows where %d of its %d placeholders sit, and toDebugSql() writes a value in place of each. prepare() records where they sit, unless its binder writes its own `?`.',
                count($this->offsets),
                count($this->parameters)
            ));
        }

        $pieces = [];
        foreach (array_values($this->parameters) as $index => $value) {
            $pieces[$this->offsets[$index]] = ['?', $this->dialect->quoteValue($value)];
        }
        foreach ($this->escapes as $offset) {
            $pieces[$offset] = ['??', '?'];
        }
        ksort($pieces);

        $sql = '';
        $at = 0;
        foreach ($pieces as $offset => [$written, $read]) {
            if ($offset < $at || substr($this->sql, $offset, strlen($written)) !== $written) {
                throw new LogicException(sprintf(
                    'The statement records %1$s at byte %2$d of its SQL, which holds no %1$s of its own there: the offsets it was made with do not match it.',
                    $written,
                    $offset
                ));
            }

            $sql .= substr($this->sql, $at, $offset - $at) . $read;
            $at = $offset + strlen($written);
        }

        return $sql . substr($this->sql, $at);
    }

    /**
     * The SQL and its values apart, as PDO is sent them: `{"sql": "...", "parameters": [...]}`
     * under `json_encode()`, a record for a log. The values are request data, and often personal.
     *
     * @return array{sql: string, parameters: list<null|bool|float|int|string>}
     */
    public function jsonSerialize(): array
    {
        return ['sql' => $this->sql, 'parameters' => array_values($this->parameters)];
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
     * A float goes as text with every digit it needs to read back as itself, and a whole one of up to
     * 17 digits without a decimal point, so that an integer column takes it. PDO would round it to the
     * digits of the `precision` setting, 14 by default, and the engine would store another value, or
     * look for one.
     *
     * @param PDOStatement $statement the statement `PDO::prepare($this->sql)` returned
     *
     * @return PDOStatement the statement given, its values bound
     */
    public function bindTo(PDOStatement $statement): PDOStatement
    {
        $types = $this->types();

        foreach (array_values($this->parameters) as $index => $value) {
            $statement->bindValue($index + 1, is_float($value) ? sprintf('%.*H', -1, $value) : $value, $types[$index]);
        }

        return $statement;
    }
}
