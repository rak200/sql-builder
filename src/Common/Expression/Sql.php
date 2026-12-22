<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use InvalidArgumentException;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;

/**
 * Raw SQL that takes values: each `?` in the template takes the next positional value and each
 * `{name}` the value given under that name, rendered as a placeholder under `prepare()` and quoted
 * inline otherwise.
 *
 * The template is SQL, written into the statement as it is; only its placeholders change. They are
 * read where PDO reads its own: outside `'…'`, `"…"`, `` `…` ``, a PostgreSQL dollar quote and a
 * `--` or block comment, all of which stay text. `??` is a literal question mark, as PDO reads it,
 * which a PostgreSQL operator such as the jsonb `?` needs.
 *
 * A line comment that runs to the end of the template is ended there with a newline, so that it
 * cannot take in what the statement writes after the fragment.
 *
 * Quoted text cannot hold a backslash, which MariaDB reads as an escape and PostgreSQL and SQLite do
 * not, so that where it ends would depend on the dialect; such text is passed as a value instead.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Sql extends Expr
{
    /**
     * Quoted text, a dollar quote, a comment, a placeholder, or a quote or comment never closed.
     *
     * A quote never closed matches on its own, and so does one around a backslash, which the
     * quoted-text patterns exclude. A dollar quote cannot start inside a name, where MariaDB and
     * PostgreSQL both allow a `$`.
     */
    private const TOKENS = <<<'REGEX'
        /'(?:[^'\\]|'')*+'|"(?:[^"\\]|"")*+"|`(?:[^`]|``)*+`|(?<![\w$])\$((?:[A-Za-z_]\w*)?)\$.*?\$\1\$|--[^\n]*+|\/\*.*?\*\/|\?\?|\?|\{([A-Za-z_]\w*)\}|['"`]|\/\*/s
        REGEX;

    /**
     * The template cut at its placeholders: text, written as it is, and the expression each
     * placeholder takes, in the order they appear. A literal question mark is a part of its own,
     * `?`, which the renderer writes `??` under `prepare()`, the spelling PDO reads as one.
     *
     * @var list<ExpressionInterface|string>
     */
    public readonly array $parts;

    /**
     * Read the template's placeholders, and match each with its value.
     *
     * @param literal-string                         $template the SQL, with a `?` for each positional value and a `{name}` for each named one
     * @param array<int|string, ExpressionInterface> $values   the positional values in order, and each named one under its name
     *
     * @throws InvalidArgumentException when a quote or a comment is never closed, quoted text holds
     *                                  a backslash, or the placeholders and the values do not match
     */
    public function __construct(
        /** The SQL, as it was given. */
        public readonly string $template,
        /** The values, as they were given. */
        public readonly array $values = []
    ) {
        $positional = array_values(array_filter($values, is_int(...), ARRAY_FILTER_USE_KEY));
        $named = array_filter($values, is_string(...), ARRAY_FILTER_USE_KEY);
        $parts = [];
        $used = [];
        $text = '';
        $offset = 0;
        $next = 0;

        preg_match_all(self::TOKENS, $template, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $match) {
            [$token, $at] = $match[0];
            $text .= substr($template, $offset, $at - $offset);
            $offset = $at + strlen($token);

            if (str_starts_with($token, '{')) {
                $used[] = $name = substr($token, 1, -1);
                $part = $named[$name] ?? throw new InvalidArgumentException("The template's {{$name}} has no value.");
            } else {
                $part = match ($token) {
                    "'", '"', '`' => throw new InvalidArgumentException("The quote at offset {$at} of the template is never closed, or what it quotes holds a backslash, which MariaDB reads as an escape and PostgreSQL and SQLite do not: pass such text as a value."),
                    '/*' => throw new InvalidArgumentException("The comment at offset {$at} of the template is never closed."),
                    '?' => $positional[$next++] ?? throw new InvalidArgumentException(sprintf('The template has more ? placeholders than positional values (%d).', count($positional))),
                    '??' => '?',
                    default => null,
                };
            }

            if ($part === null) {
                // A line comment that runs to the end of the template ends there, or it would take in
                // whatever the statement writes after the fragment: a WHERE, say.
                $text .= str_starts_with($token, '--') && $offset === strlen($template) ? "{$token}\n" : $token;

                continue;
            }

            if ($text !== '') {
                $parts[] = $text;
            }

            $parts[] = $part;
            $text = '';
        }

        $text .= substr($template, $offset);

        if ($text !== '') {
            $parts[] = $text;
        }

        if ($next < count($positional)) {
            throw new InvalidArgumentException(sprintf('The template has fewer ? placeholders (%d) than positional values (%d).', $next, count($positional)));
        }

        $unused = array_diff_key($named, array_flip($used));

        if ($unused !== []) {
            throw new InvalidArgumentException('The template has no placeholder for ' . implode(', ', array_map(static fn (string $name): string => "{{$name}}", array_keys($unused))) . '.');
        }

        $this->parts = $parts;
    }
}
