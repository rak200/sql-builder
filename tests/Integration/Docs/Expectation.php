<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration\Docs;

use LogicException;

/**
 * What an output comment says its statement renders.
 *
 * An output comment is the run of `//` comments that follows a statement, on its last line or on
 * the lines right after it, with no blank line between. Its lines read:
 *
 * - `<labels>: <text>` starts an expectation. The labels are dialects (`default`, `MariaDB`,
 *   `PostgreSQL`, `SQLite`, separated by commas) or one of `sql` and `parameters`.
 * - `<text>` with no label starts an unlabeled expectation, or continues the one above it.
 * - An empty `//` ends the expectation above it.
 *
 * In the text, `...` or `…` stands for any run of characters, a space on either side of it
 * included, and ` — ` starts a note that is not compared. Runs of whitespace compare as one space.
 *
 * @internal
 */
final readonly class Expectation
{
    /** The dialect labels, each the name a reader knows the engine by. */
    public const array DIALECTS = ['default', 'MariaDB', 'PostgreSQL', 'SQLite'];

    /**
     * @param string       $page     the page, relative to the repository root
     * @param int          $line     the page line the expectation starts on
     * @param list<string> $labels   dialects, or one of `sql` and `parameters`; none for the default
     *                               rendering
     * @param string       $expected the text it compares, wildcards included and the note left out
     */
    public function __construct(
        public string $page,
        public int $line,
        public array $labels,
        public string $expected,
    ) {}

    /**
     * Read the expectations of one output comment.
     *
     * @param string                               $page     the page, relative to the repository root
     * @param list<array{line: int, text: string}> $comments its lines, without the `//`
     *
     * @return list<self>
     */
    public static function fromComment(string $page, array $comments): array
    {
        $dialect = implode('|', self::DIALECTS);
        $label = '/^(?<labels>(?:' . $dialect . ')(?:, (?:' . $dialect . '))*|sql|parameters):(?: +(?<text>.*))?$/';

        $expectations = [];
        $current = null;

        foreach ($comments as $comment) {
            $text = trim($comment['text']);

            if ($text === '') {
                $expectations[] = $current;
                $current = null;

                continue;
            }

            if (preg_match($label, $text, $match) === 1) {
                $expectations[] = $current;
                $current = ['line' => $comment['line'], 'labels' => explode(', ', $match['labels']), 'text' => [$match['text'] ?? '']];

                continue;
            }

            if ($current === null) {
                $current = ['line' => $comment['line'], 'labels' => [], 'text' => [$text]];

                continue;
            }

            $current['text'][] = $text;
        }

        $expectations[] = $current;

        return array_map(
            static fn (array $expectation): self => new self(
                $page,
                $expectation['line'],
                $expectation['labels'],
                explode(' — ', trim(implode(' ', $expectation['text'])), 2)[0],
            ),
            array_values(array_filter($expectations)),
        );
    }

    /** Whether a rendering is what the comment says. */
    public function matches(string $actual): bool
    {
        $pieces = preg_split('/ ?(?:\.\.\.|…) ?/u', self::normalize($this->expected));

        if ($pieces === false) {
            throw new LogicException($this->location() . ' is not valid UTF-8.');
        }

        $pattern = implode('.*?', array_map(static fn (string $piece): string => preg_quote($piece, '/'), $pieces));

        return preg_match('/^' . $pattern . '$/su', self::normalize($actual)) === 1;
    }

    /** Where the expectation is written, as `page:line`. */
    public function location(): string
    {
        return $this->page . ':' . $this->line;
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
