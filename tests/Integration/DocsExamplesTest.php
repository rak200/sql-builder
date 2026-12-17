<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Tests\Integration\Docs\CodeBlock;
use Rak200\SqlBuilder\Tests\Integration\Docs\ExampleScript;
use Rak200\SqlBuilder\Tests\Integration\Docs\Observations;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every `php` block of the documentation runs, and renders what its output comments say.
 *
 * The pages are the markdown files at the repository root and under `docs/`, `CHANGELOG.md` aside,
 * which records releases rather than the API as it stands. Each page runs top to bottom as one
 * script; {@see ExampleScript} says how, and {@see Docs\Expectation} what an output comment may say.
 *
 * What this does not reach: a comment inside a statement, such as one beside a link of a chain, is
 * read as prose; so is a comment with a blank line between it and the statement above it. Prose is
 * never compared.
 *
 * @internal
 */
#[CoversNothing]
final class DocsExamplesTest extends TestCase
{
    /** In a process of its own, so that a fatal error in one page leaves the others to run. */
    #[DataProvider('pages')]
    #[RunInSeparateProcess]
    public function testEveryExampleRunsAndRendersWhatItsCommentsSay(string $page): void
    {
        $script = ExampleScript::build(CodeBlock::fromMarkdown($page, self::read($page)));
        $failures = $script->run(new Observations($script->expectations));

        self::assertCount(0, $failures, implode("\n\n", $failures));
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        foreach (self::markdown() as $page) {
            if (CodeBlock::fromMarkdown($page, self::read($page)) !== []) {
                yield $page => [$page];
            }
        }
    }

    /**
     * The pages: the root's markdown files and everything under `docs/`, sorted.
     *
     * @return list<string>
     */
    private static function markdown(): array
    {
        $root = self::root();
        $pages = array_map(static fn (string $path): string => basename($path), glob($root . '/*.md') ?: []);
        $docs = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/docs', RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($docs as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'md') {
                $pages[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        $pages = array_values(array_diff($pages, ['CHANGELOG.md']));
        sort($pages);

        return $pages;
    }

    private static function read(string $page): string
    {
        return (string) file_get_contents(self::root() . '/' . $page);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
