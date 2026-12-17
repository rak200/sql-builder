<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration\Docs;

/**
 * One fenced `php` block of a markdown page, and the page line its code starts on.
 *
 * @internal
 */
final readonly class CodeBlock
{
    /**
     * @param string $page the page, relative to the repository root
     * @param int    $line the page line of the block's first line of code
     * @param string $code the code, without the fence and without the fence's indentation
     */
    public function __construct(
        public string $page,
        public int $line,
        public string $code,
    ) {}

    /**
     * The page's `php` blocks, in order.
     *
     * A fence may be indented, as inside a list item, and its code loses that indentation. A block
     * whose fence names anything else, or names `php` and more, is not one of them.
     *
     * @return list<self>
     */
    public static function fromMarkdown(string $page, string $markdown): array
    {
        $blocks = [];
        $open = null;

        foreach (explode("\n", $markdown) as $index => $line) {
            if ($open === null) {
                if (preg_match('/^( *)```php\s*$/', $line, $fence) === 1) {
                    $open = ['indent' => strlen($fence[1]), 'line' => $index + 2, 'code' => []];
                }

                continue;
            }

            if (preg_match('/^ *```\s*$/', $line) === 1) {
                $blocks[] = new self($page, $open['line'], implode("\n", $open['code']) . "\n");
                $open = null;

                continue;
            }

            $open['code'][] = (string) preg_replace('/^ {0,' . $open['indent'] . '}/', '', $line);
        }

        return $blocks;
    }
}
