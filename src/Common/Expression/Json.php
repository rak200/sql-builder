<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * The JSON at a path in a document, or the document itself where the path is empty.
 *
 * Each step of the path is an object's key, a string, or an array's index, an integer from 0: `'0'`
 * reads a key and `0` an element. A step that finds nothing gives NULL. Each method returns a new
 * expression and leaves this one as it is, so one document can be read at several paths.
 *
 * PostgreSQL reads the document as `jsonb`, through a cast. MariaDB reads it with `JSON_EXTRACT()`,
 * and SQLite with `->`, each taking the path as text in the SQL/JSON path language.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Json extends Expr
{
    /** The document the path is read in: a JSON column, or an expression that gives JSON text. */
    public readonly ExpressionInterface $document;

    /**
     * Read a document, an expression or a column named by a string, at a path.
     *
     * @param list<int|string> $path
     *
     * @throws InvalidArgumentException for an index below 0, or a key that is not valid UTF-8
     */
    public function __construct(
        mixed $document,
        /**
         * The keys and indexes, outermost first; empty for the document itself.
         *
         * @var list<int|string>
         */
        public readonly array $path = []
    ) {
        $this->document = self::normalize($document);

        foreach ($path as $step) {
            if (is_int($step) && $step < 0) {
                throw new InvalidArgumentException("A JSON index counts from 0, so {$step} reads no element.");
            }

            if (is_string($step) && !mb_check_encoding($step, 'UTF-8')) {
                throw new InvalidArgumentException('A JSON key must be valid UTF-8.');
            }
        }
    }

    /**
     * The JSON at a path below this one, each step a key or an index from 0.
     *
     * @throws InvalidArgumentException for an index below 0, or a key that is not valid UTF-8
     */
    public function path(int|string $step, int|string ...$steps): self
    {
        return new self($this->document, [...$this->path, $step, ...array_values($steps)]);
    }

    /**
     * The value at this path as text: a string as itself, a number as the document writes it, `true`
     * and `false` as those words, and an object or an array as its JSON text. A JSON `null`, like a
     * path that finds nothing, gives NULL.
     */
    public function text(): JsonText
    {
        return new JsonText($this);
    }

    /**
     * Whether the value at this path has a key, a string, or an index, an integer from 0. A key whose
     * value is a JSON `null` is there; in a NULL document nothing is.
     *
     * @throws InvalidArgumentException for an index below 0, or a key that is not valid UTF-8
     */
    public function hasKey(int|string $key): JsonHasKey
    {
        return new JsonHasKey($this->path($key));
    }

    /**
     * The path in the SQL/JSON path language, as MariaDB and SQLite take it: `$` for the document,
     * then `."key"` for a key and `[0]` for an index.
     *
     * A key is written as `json_encode()` writes it with `JSON_UNESCAPED_UNICODE` and
     * `JSON_UNESCAPED_SLASHES`, because MariaDB, and SQLite 3.40 where 3.46 does not, compare a key as
     * the document spells it, escapes included: a document encoded with those flags is one whose keys
     * they find.
     */
    public function jsonPath(): string
    {
        $path = '$';

        foreach ($this->path as $step) {
            // The constructor refused a key that is not valid UTF-8, the one json_encode() fails on.
            $path .= is_int($step) ? "[{$step}]" : '.' . json_encode($step, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return $path;
    }
}
