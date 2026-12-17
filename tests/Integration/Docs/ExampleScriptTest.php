<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration\Docs;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The harness that runs the documentation's examples fails where an example is wrong, and only
 * there: each test here is a page of one or two blocks.
 *
 * @internal
 */
#[CoversNothing]
final class ExampleScriptTest extends TestCase
{
    private const string IMPORTS = "```php\nuse Rak200\\SqlBuilder\\Common\\Expr;\nuse Rak200\\SqlBuilder\\Dml\\Select;\n```\n\n";

    public function testAStatementThatRendersWhatItsCommentSaysPasses(): void
    {
        self::assertSame([], self::failuresOf("```php\nExpr::ref('u.id'); // `u`.`id`\n```\n"));
    }

    public function testAMismatchNamesThePageLineAndBothTexts(): void
    {
        self::assertSame(
            ["page.md:8\n  expected: `u`.`name`\n  actual:   `u`.`id`"],
            self::failuresOf("```php\nExpr::ref('u.id');\n// `u`.`name`\n```\n"),
        );
    }

    public function testACommentOnTheLinesRightAfterAStatementContinuesIt(): void
    {
        self::assertSame([], self::failuresOf("```php\nSelect::create()->from('t')\n    ->where(Expr::ref('a'));\n// SELECT * FROM `t`\n//   WHERE `a`\n```\n"));
    }

    public function testACommentAfterABlankLineOrInsideAStatementIsProse(): void
    {
        self::assertSame([], self::failuresOf("```php\nSelect::create()\n    ->from('t') // not the output\n    ->limit(1);\n\n// nor is this\nExpr::ref('a');\n```\n"));
    }

    public function testAWildcardStandsForAnyTextAndANoteIsNotCompared(): void
    {
        self::assertSame([], self::failuresOf("```php\nSelect::create()->from('t')->limit(1); // SELECT ... LIMIT 1 — the first row\n```\n"));
    }

    public function testADialectLabelRendersThroughThatDialect(): void
    {
        self::assertSame([], self::failuresOf("```php\nExpr::ref('u.id');\n// PostgreSQL:      \"u\".\"id\"\n// default, SQLite: `u`.`id`\n```\n"));
        self::assertSame(
            ["page.md:7 (MariaDB)\n  expected: \"u\".\"id\"\n  actual:   `u`.`id`"],
            self::failuresOf("```php\nExpr::ref('u.id'); // MariaDB: \"u\".\"id\"\n```\n"),
        );
    }

    public function testSqlAndParametersReadTheValuePrepared(): void
    {
        self::assertSame([], self::failuresOf("```php\nExpr::eq('a', 5);\n// sql:        (`a` = ?)\n// parameters: [5]\n```\n"));
    }

    public function testAThrownExceptionReadsAsItsClassAndMessage(): void
    {
        self::assertSame([], self::failuresOf("```php\nExpr::param(0); // LogicException: ParameterExpression can only be rendered through prepare()...\n```\n"));
    }

    public function testWhatAStatementEchoesIsItsOutput(): void
    {
        self::assertSame([], self::failuresOf("```php\necho Select::create()->from('t'); // SELECT * FROM `t`\n```\n"));
    }

    public function testAnExceptionNoCommentExpectsStopsThePageAtItsLine(): void
    {
        $failures = self::failuresOf("```php\n\$a = 1;\necho Expr::param(0);\nExpr::ref('a'); // `a`\n```\n");

        self::assertCount(1, $failures);
        self::assertStringStartsWith("page.md:8\n  stopped: LogicException: ParameterExpression can only be rendered", $failures[0]);
    }

    public function testAWarningStopsThePage(): void
    {
        self::assertSame(
            ["page.md:7\n  stopped: ErrorException: Undefined variable \$query"],
            self::failuresOf("```php\necho \$query;\n```\n"),
        );
    }

    public function testACommentThePageNeverReachesFails(): void
    {
        self::assertSame(
            ["page.md:11\n  never reached"],
            self::failuresOf("```php\nreturn;\n```\n\n```php\nExpr::ref('a'); // `a`\n```\n"),
        );
    }

    public function testAnImportReachesEveryBlockOfItsPageAndASecondOneBindingItsNameIsRefused(): void
    {
        self::assertSame([], self::failuresOf("```php\nWindow::create();\n```\n\n```php\nuse Rak200\\SqlBuilder\\Common\\Window;\n```\n", imports: false));
        self::assertSame(
            ["page.md\n  imports two things as Column: Rak200\\SqlBuilder\\Ddl\\Column and Rak200\\SqlBuilder\\Common\\Expression\\Column"],
            self::failuresOf("```php\nuse Rak200\\SqlBuilder\\Ddl\\Column;\nuse Rak200\\SqlBuilder\\Common\\Expression\\Column;\n```\n", imports: false),
        );
    }

    public function testAnIndentedFenceIsABlockAndAnotherLanguageIsNot(): void
    {
        self::assertSame(
            ["page.md:9\n  expected: `b`\n  actual:   `a`"],
            self::failuresOf("1. A step:\n\n   ```php\n   Expr::ref('a'); // `b`\n   ```\n\n```sql\nSELECT nonsense;\n```\n"),
        );
    }

    public function testABlockThatOpensWithATagKeepsItsLines(): void
    {
        self::assertSame(
            ["page.md:9\n  expected: `b`\n  actual:   `a`"],
            self::failuresOf("```php\n<?php\n\nExpr::ref('a'); // `b`\n```\n"),
        );
    }

    /**
     * The failures of a page: the imports block, then the markdown given, at `page.md`.
     *
     * @return list<string>
     */
    private static function failuresOf(string $markdown, bool $imports = true): array
    {
        $script = ExampleScript::build(CodeBlock::fromMarkdown('page.md', ($imports ? self::IMPORTS : '') . $markdown));

        return $script->run(new Observations($script->expectations));
    }
}
