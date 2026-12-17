<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration\Docs;

use ErrorException;
use LogicException;
use PhpToken;
use Throwable;

/**
 * A page's examples as one script, which runs them top to bottom in one scope and hands each
 * statement that has an output comment to {@see Observations}.
 *
 * The `use` statements of every block are gathered at the top, so an import reaches every block of
 * its page. Nothing else is supplied: a page defines every variable it uses, and any warning or
 * notice stops it. Each block keeps its lines, so a line of the script names a line of the page.
 *
 * @internal
 */
final class ExampleScript
{
    /**
     * @param string                                     $source       the script
     * @param array<int, list<Expectation>>              $expectations what each output comment says,
     *                                                                 by statement number
     * @param list<array{script: int, block: CodeBlock}> $blocks       the script line each block
     *                                                                 starts on
     * @param list<string>                               $problems     what keeps the script from
     *                                                                 running at all
     */
    private function __construct(
        public readonly string $source,
        public readonly array $expectations,
        private readonly array $blocks,
        private readonly array $problems,
    ) {}

    /**
     * The script for a page's blocks.
     *
     * @param list<CodeBlock> $blocks the page's blocks, in order
     */
    public static function build(array $blocks): self
    {
        $imports = [];
        $bodies = [];
        $expectations = [];
        $problems = [];
        $statement = 0;

        foreach ($blocks as $block) {
            $instrumented = self::instrument($block, $statement);
            $bodies[] = [$block, $instrumented['body']];
            $expectations += $instrumented['expectations'];
            $problems = [...$problems, ...$instrumented['problems']];

            foreach ($instrumented['imports'] as $import) {
                $imports[$import] = $block;
            }
        }

        $problems = [...$problems, ...self::conflicts($imports)];
        $source = "<?php\n\ndeclare(strict_types=1);\n\n" . implode("\n", array_keys($imports)) . "\n\n";
        $line = substr_count($source, "\n") + 1;
        $starts = [];

        foreach ($bodies as [$block, $body]) {
            $starts[] = ['script' => $line, 'block' => $block];
            $source .= $body;
            $line += substr_count($body, "\n");
        }

        return new self($source, $expectations, $starts, $problems);
    }

    /**
     * Run the script, and return every failure: an output comment that disagrees with its
     * statement, one never reached, or what stopped the page.
     *
     * @return list<string>
     */
    public function run(Observations $observations): array
    {
        if ($this->problems !== []) {
            return $this->problems;
        }

        $path = tempnam(sys_get_temp_dir(), 'sqlb-docs-');

        if ($path === false || file_put_contents($path, $this->source) === false) {
            throw new LogicException('The page\'s script could not be written.');
        }

        // A fatal error ends the process before any catch: this names the page line it came from.
        register_shutdown_function(function () use ($path): void {
            $error = error_get_last();

            if ($error !== null && $error['file'] === $path) {
                fwrite(STDERR, $this->locate($error['line']) . ': ' . $error['message'] . "\n");
            }
        });
        // Every warning and notice stops the page, whatever error_reporting() says: PHPUnit lowers it
        // to the fatal levels while a test runs, and an example has no business silencing one.
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        ob_start();

        try {
            (static function (Observations $__docs, string $__docsScript): void {
                require $__docsScript;
            })($observations, $path);
        } catch (Throwable $thrown) {
            return [...$observations->mismatches(), $this->stopped($thrown, $path)];
        } finally {
            ob_end_clean();
            restore_error_handler();
            unlink($path);
        }

        return [...$observations->mismatches(), ...$observations->unreached()];
    }

    /** The page line a line of the script comes from, as `page:line`. */
    public function locate(int $line): string
    {
        $found = null;

        foreach ($this->blocks as $start) {
            if ($start['script'] <= $line) {
                $found = $start;
            }
        }

        return $found === null
            ? $this->page() . ', among its imports'
            : $found['block']->page . ':' . ($found['block']->line + $line - $found['script']);
    }

    /**
     * @return array{body: string, imports: list<string>, expectations: array<int, list<Expectation>>, problems: list<string>}
     */
    private static function instrument(CodeBlock $block, int &$statement): array
    {
        $tagged = str_starts_with(ltrim($block->code), '<?php');
        $tokens = array_values(PhpToken::tokenize($tagged ? $block->code : "<?php\n" . $block->code));
        $pageLine = static fn (int $line): int => $block->line + $line - ($tagged ? 1 : 2);

        $body = '';
        $imports = [];
        $expectations = [];
        $problems = [];
        $count = count($tokens);

        for ($index = 0; $index < $count; ++$index) {
            $token = $tokens[$index];

            if ($token->is(T_OPEN_TAG)) {
                $body .= $tagged ? self::newlines($token->text) : '';

                continue;
            }

            if ($token->isIgnorable()) {
                $body .= $token->text;

                continue;
            }

            $end = self::end($tokens, $index);
            $kind = self::kind($tokens, $index);
            $text = self::text($tokens, $index, $end);
            $comment = self::comment($tokens, $end);

            if ($kind === 'use') {
                $imports[] = (string) preg_replace('/\s+/', ' ', $text);
                $body .= self::newlines($text);
            } elseif ($kind === 'declare' || $kind === 'namespace') {
                $body .= self::newlines($text);

                if ($kind === 'namespace') {
                    $problems[] = $block->page . ':' . $pageLine($token->line) . "\n  a page's examples share one namespace, so no block declares one";
                }
            } elseif ($comment === []) {
                $body .= $text;
            } elseif ($kind !== 'expression' && $kind !== 'echo') {
                $body .= $text;
                $problems[] = $block->page . ':' . $pageLine($comment[0]['line']) . "\n  an output comment follows a statement that has no value";
            } else {
                $expectations[++$statement] = Expectation::fromComment($block->page, array_map(
                    static fn (array $line): array => ['line' => $pageLine($line['line']), 'text' => $line['text']],
                    $comment,
                ));
                $body .= self::observed($tokens, $index, $end, $kind, $statement);
            }

            $index = $end;
        }

        return ['body' => $body, 'imports' => $imports, 'expectations' => $expectations, 'problems' => $problems];
    }

    /**
     * The index of a statement's last token: its `;`, or the `}` that closes a declaration or a
     * control structure with nothing after it, such as an `else`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function end(array $tokens, int $start): int
    {
        $braced = in_array(self::kind($tokens, $start), ['declaration', 'control'], true);
        $depth = 0;
        $count = count($tokens);

        for ($index = $start; $index < $count; ++$index) {
            $token = $tokens[$index];

            if ($token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                ++$depth;
            } elseif ($token->is([')', ']', '}'])) {
                --$depth;

                if ($depth === 0 && $braced && $token->is('}') && !self::continues($tokens, $start, $index)) {
                    return $index;
                }
            } elseif ($depth === 0 && $token->is(';')) {
                return $index;
            }
        }

        return $count - 1;
    }

    /**
     * Whether a control structure goes on after a closing brace: an `else`, a `catch`, or the
     * `while` of a `do`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function continues(array $tokens, int $start, int $brace): bool
    {
        $next = self::next($tokens, $brace);

        return $next !== null
            && ($next->is([T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY]) || ($next->is(T_WHILE) && $tokens[$start]->is(T_DO)));
    }

    /** @param list<PhpToken> $tokens */
    private static function kind(array $tokens, int $start): string
    {
        $token = $tokens[$start];

        return match (true) {
            $token->is(T_USE) => 'use',
            $token->is(T_ECHO) => 'echo',
            $token->is(T_DECLARE) => 'declare',
            $token->is(T_NAMESPACE) => 'namespace',
            $token->is([T_CLASS, T_FINAL, T_ABSTRACT, T_READONLY, T_INTERFACE, T_TRAIT, T_ENUM, T_ATTRIBUTE]),
            $token->is(T_FUNCTION) && self::next($tokens, $start)?->is(T_STRING) => 'declaration',
            $token->is([T_IF, T_FOREACH, T_FOR, T_WHILE, T_DO, T_SWITCH, T_TRY]) => 'control',
            default => 'expression',
        };
    }

    /**
     * The output comment after a statement's last token: the `//` lines that start on that line or
     * the next, each on the line after the one before.
     *
     * @param list<PhpToken> $tokens
     *
     * @return list<array{line: int, text: string}>
     */
    private static function comment(array $tokens, int $end): array
    {
        $last = $tokens[$end]->line + substr_count($tokens[$end]->text, "\n");
        $comment = [];
        $count = count($tokens);

        for ($index = $end + 1; $index < $count; ++$index) {
            $token = $tokens[$index];

            if ($token->is(T_WHITESPACE)) {
                continue;
            }

            if (!$token->is(T_COMMENT) || !str_starts_with($token->text, '//')) {
                break;
            }

            if ($token->line !== $last + 1 && ($comment !== [] || $token->line !== $last)) {
                break;
            }

            $comment[] = ['line' => $token->line, 'text' => substr(rtrim($token->text), 2)];
            $last = $token->line;
        }

        return $comment;
    }

    /**
     * A statement rewritten to hand its value, or what it echoes or throws, to the observations.
     * It keeps its lines.
     *
     * @param list<PhpToken> $tokens
     */
    private static function observed(array $tokens, int $start, int $end, string $kind, int $statement): string
    {
        $last = $tokens[$end]->is(';') ? $end - 1 : $end;
        $caught = ' } catch (\Throwable $__docsError) { $__docsValue = $__docsError; }';
        $observe = ' $__docs->observe(' . $statement . ', $__docsValue);';

        if ($kind === 'echo') {
            return '\ob_start(); try { echo' . self::text($tokens, $start + 1, $last)
                . '; $__docsValue = (string) \ob_get_contents();' . $caught . ' finally { \ob_end_clean(); }' . $observe;
        }

        return 'try { $__docsValue = (' . self::text($tokens, $start, $last) . ');' . $caught . $observe;
    }

    /**
     * Two imports of one page that bind one name to two different things.
     *
     * @param array<string, CodeBlock> $imports
     *
     * @return list<string>
     */
    private static function conflicts(array $imports): array
    {
        $bound = [];
        $problems = [];

        foreach ($imports as $import => $block) {
            foreach (self::names($import) as $key => [$name, $target]) {
                $known = $bound[$key] ?? null;

                if ($known !== null && strcasecmp($known, $target) !== 0) {
                    $problems[] = $block->page . "\n  imports two things as " . $name . ': ' . $known . ' and ' . $target;
                }

                $bound[$key] ??= $target;
            }
        }

        return $problems;
    }

    /**
     * The names a `use` statement binds, each keyed by its kind and its lower-cased name, with the
     * name as written and what it names.
     *
     * @return array<string, array{string, string}>
     */
    private static function names(string $import): array
    {
        preg_match('/^use\s+(?:(?<space>function|const)\s+)?(?<list>.+?);$/s', $import, $parts);
        $space = $parts['space'] ?? '';
        $list = $parts['list'] ?? '';
        $prefix = '';

        if (preg_match('/^(?<prefix>[^{]*)\{(?<items>.*)\}$/s', $list, $group) === 1) {
            $prefix = $group['prefix'];
            $list = $group['items'];
        }

        $names = [];

        foreach (explode(',', $list) as $item) {
            $words = preg_split('/\s+as\s+/i', trim($item)) ?: [];
            $target = ltrim($prefix . ($words[0] ?? ''), '\\');
            $alias = $words[1] ?? substr((string) strrchr('\\' . $target, '\\'), 1);
            $names[$space . ':' . strtolower($alias)] = [$alias, $target];
        }

        return $names;
    }

    private function stopped(Throwable $thrown, string $path): string
    {
        $line = $thrown->getFile() === $path ? $thrown->getLine() : null;

        foreach ($thrown->getTrace() as $frame) {
            if ($line === null && ($frame['file'] ?? null) === $path) {
                $line = $frame['line'] ?? null;
            }
        }

        $where = $line === null ? $this->page() : $this->locate($line);

        return $where . "\n  stopped: " . Rendering::of($thrown, '');
    }

    /** The page the script comes from. */
    private function page(): string
    {
        return $this->blocks === [] ? 'the page' : $this->blocks[0]['block']->page;
    }

    /** @param list<PhpToken> $tokens */
    private static function next(array $tokens, int $index): ?PhpToken
    {
        $count = count($tokens);

        for (++$index; $index < $count; ++$index) {
            if (!$tokens[$index]->isIgnorable()) {
                return $tokens[$index];
            }
        }

        return null;
    }

    /** @param list<PhpToken> $tokens */
    private static function text(array $tokens, int $from, int $to): string
    {
        return implode('', array_map(static fn (PhpToken $token): string => $token->text, array_slice($tokens, $from, $to - $from + 1)));
    }

    private static function newlines(string $text): string
    {
        return str_repeat("\n", substr_count($text, "\n"));
    }
}
