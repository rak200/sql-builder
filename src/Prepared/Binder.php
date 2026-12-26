<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Prepared;

use InvalidArgumentException;
use LogicException;
use Rak200\SqlBuilder\Dialect\Dialect;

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
 * While {@see marking()}, it writes a mark in place of each placeholder instead, which
 * {@see prepared()} turns back into `?` in the finished SQL, recording where each one sits.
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

    /** @var array<int|string, int|string> The keys whose value has to be a UUID, each indexed by itself. */
    protected array $uuids = [];

    /**
     * The random part of every mark, which {@see marking()} draws, so that no text a statement holds
     * can pass for one; null while the binder writes `?` itself.
     */
    private ?string $marks = null;

    /**
     * Bind a value and return its placeholder: `?`, or while {@see marking()}, a mark that
     * {@see prepared()} writes as `?`.
     *
     * - Null key → an anonymous value, in a position of its own.
     * - Int or string key → a position recorded under the key. The key's first appearance stores
     *   the value it is given, and each later appearance repeats that value.
     *
     * @param mixed           $value the value, kept on the key's first appearance
     * @param null|int|string $key   the key that rebinds it; null for an anonymous value
     *
     * @return string the placeholder to emit, or its mark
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

        return $this->marks === null ? '?' : $this->mark('P' . (count($this->values) - 1));
    }

    /**
     * Have the prepared statement check the value of a key as a UUID, now and whenever it is given
     * another, with {@see Dialect::checkUuid()}. The renderer of `Expr::uuid()` asks for it.
     *
     * @param int|string $key the key the value is bound under
     */
    public function expectUuid(int|string $key): void
    {
        $this->uuids[$key] = $key;
    }

    /**
     * The text a literal question mark takes in SQL bound for PDO: `??`, which PDO passes to the
     * engine as one `?`, where it reads a lone one as a placeholder. While {@see marking()}, a mark
     * that {@see prepared()} writes as `??`.
     */
    public function questionMark(): string
    {
        return $this->marks === null ? '??' : $this->mark('Q');
    }

    /**
     * Write a mark in place of each placeholder and each literal question mark from now on, which
     * {@see prepared()} finds again in the finished SQL, to record where each one sits there.
     *
     * The SQL is put together from pieces, so no piece knows where it will sit in the whole: only
     * the finished SQL does. `prepare()` turns marking on before it renders.
     *
     * @return static this binder, marking
     */
    public function marking(): static
    {
        $this->marks = bin2hex(random_bytes(8));

        return $this;
    }

    /**
     * The prepared statement for SQL rendered through this binder, with the values it bound.
     *
     * Each mark in the SQL becomes the `?` or the `??` it stands for, and the statement records
     * where each sits, which {@see PreparedStatement::toDebugSql()} reads. SQL with no placeholder
     * mark, from a binder that is not marking or a subclass whose `bind()` writes its own `?`, makes
     * a statement that does not know where its placeholders sit.
     *
     * @param string       $sql     the SQL rendered through this binder
     * @param null|Dialect $dialect the dialect it was rendered for, which converts each value
     *
     * @throws InvalidArgumentException when a value is one the dialect cannot convert, or a value in
     *                                  `Expr::uuid()` is not a UUID and the dialect refuses it
     * @throws LogicException           when the SQL holds a placeholder's mark out of the order its
     *                                  value was bound in, holds one twice, or leaves one out: a
     *                                  renderer that moved, copied or dropped a piece holding one,
     *                                  whose values would then bind to the wrong placeholders
     */
    public function prepared(string $sql, ?Dialect $dialect = null): PreparedStatement
    {
        $values = $this->values();
        $text = '';
        $offsets = [];
        $escapes = [];
        $at = 0;

        if ($this->marks !== null) {
            preg_match_all("/\x01{$this->marks}(?:P(\\d+)|Q)\x02/", $sql, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            foreach ($found as $mark) {
                $text .= substr($sql, $at, $mark[0][1] - $at);
                $at = $mark[0][1] + strlen($mark[0][0]);

                if (!isset($mark[1])) {
                    $escapes[] = strlen($text);
                    $text .= '??';

                    continue;
                }

                $index = (int) $mark[1][0];
                if ($index !== count($offsets)) {
                    throw new LogicException(sprintf(
                        'The SQL holds placeholder %d where placeholder %d belongs: a renderer moved, copied or dropped a piece holding one, and the values would bind to the wrong placeholders.',
                        $index,
                        count($offsets)
                    ));
                }

                $offsets[] = strlen($text);
                $text .= '?';
            }
        }

        if ($offsets !== [] && count($offsets) !== count($values)) {
            throw new LogicException(sprintf(
                'The SQL holds %d of the %d placeholders bound: a renderer dropped a piece holding one, and the values would bind to the wrong placeholders.',
                count($offsets),
                count($values)
            ));
        }

        return new PreparedStatement($text . substr($sql, $at), $values, $this->positions(), $dialect, $offsets, $escapes, $this->uuids);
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

    /** A mark that {@see prepared()} finds again, around what it stands for. */
    private function mark(string $what): string
    {
        return "\x01{$this->marks}{$what}\x02";
    }
}
