<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Column as ColumnReference;
use Rak200\SqlBuilder\Common\Expression\Sql;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\SqlExpressionRenderer;
use Rak200\SqlBuilder\Dml\Select;

/**
 * `Expr::sql()`: raw SQL whose placeholders take values, read where PDO reads its own (#76).
 *
 * @internal
 */
#[CoversClass(Sql::class)]
#[CoversClass(SqlExpressionRenderer::class)]
#[CoversClass(Expression::class)]
final class SqlExpressionTest extends TestCase
{
    public function testEachPositionalValueBindsWhereItsPlaceholderStands(): void
    {
        $prepared = Select::create()->from('docs')->where(Expression::sql('ts_rank(doc, plainto_tsquery(?)) > ?', 'cat', 0.1))->prepare(new PostgresDialect());

        $this->assertSame('SELECT * FROM "docs" WHERE ts_rank(doc, plainto_tsquery(?)) > ?', $prepared->sql);
        $this->assertSame(['cat', 0.1], $prepared->parameters);
    }

    /** Inline, each value is quoted by the dialect, a string included, and an expression renders as it does anywhere. */
    public function testANamedValueIsQuotedInlineAndAnExpressionRendersAsItself(): void
    {
        $fragment = Expression::sql('{col} @> {val}::jsonb', col: Expression::ref('tags'), val: '["it\'s"]');

        $this->assertSame('"tags" @> \'["it\'\'s"]\'::jsonb', $fragment->toSql(new PostgresDialect()));
        $this->assertSame('`tags` @> \'["it\'\'s"]\'::jsonb', $fragment->toSql(new DefaultDialect()));
    }

    /** Positional and named values bind in the order their placeholders stand, and a name used twice binds twice. */
    public function testValuesBindInTheOrderTheirPlaceholdersStand(): void
    {
        $prepared = Select::create()->from('t')->where(Expression::sql('{a} < ? AND ? < {b} AND {a} <> {b}', 2, 3, b: 4, a: 1))->prepare(new DefaultDialect());

        $this->assertSame('SELECT * FROM `t` WHERE ? < ? AND ? < ? AND ? <> ?', $prepared->sql);
        $this->assertSame([1, 2, 3, 4, 1, 4], $prepared->parameters);
    }

    /** `??` is one question mark: as PDO reads one under `prepare()`, and as the engine does inline. */
    public function testADoubledQuestionMarkIsALiteralOne(): void
    {
        $fragment = Expression::sql('{col} ?? ? AND {col} ??| ?', 'a', 'b', col: Expression::ref('tags'));
        $prepared = Select::create()->from('docs')->where($fragment)->prepare(new PostgresDialect());

        $this->assertSame('SELECT * FROM "docs" WHERE "tags" ?? ? AND "tags" ??| ?', $prepared->sql);
        $this->assertSame(['a', 'b'], $prepared->parameters);
        $this->assertSame('"tags" ? \'a\' AND "tags" ?| \'b\'', $fragment->toSql(new PostgresDialect()));
    }

    /**
     * Quoted text, a dollar quote and a comment keep their `?`, `??` and `{name}` as text, in both
     * renderings, and the placeholder after each still takes its value.
     *
     * @param literal-string $template
     */
    #[DataProvider('texts')]
    public function testQuotedTextAndCommentsAreText(string $template, string $inline): void
    {
        $fragment = Expression::sql($template, 1);
        $prepared = $fragment->prepare(new DefaultDialect());

        $this->assertSame($inline, $fragment->toSql(new DefaultDialect()));
        $this->assertSame($template, $prepared->sql);
        $this->assertSame([1], $prepared->parameters);
    }

    /**
     * Each kind of text, and the fragment it renders inline with the value `1`.
     *
     * @return iterable<string, array{literal-string, string}>
     */
    public static function texts(): iterable
    {
        yield 'a string' => ["'?' = ?", "'?' = 1"];

        yield 'a string with a doubled quote' => ["'it''s ?' = ?", "'it''s ?' = 1"];

        yield 'two strings side by side' => ["'a' '?' = ?", "'a' '?' = 1"];

        yield 'a string holding ??' => ["'??' = ?", "'??' = 1"];

        yield 'a string holding a name' => ["'{a}' = ?", "'{a}' = 1"];

        yield 'a double-quoted name' => ['"a?" = ?', '"a?" = 1'];

        yield 'a double-quoted name with a doubled quote' => ['"a""?" = ?', '"a""?" = 1'];

        yield 'a backtick name' => ['`a?` = ?', '`a?` = 1'];

        yield 'a backtick name with a doubled backtick' => ['`a``?` = ?', '`a``?` = 1'];

        yield 'a line comment' => ["? -- what?\n", "1 -- what?\n"];

        yield 'a block comment over two lines' => ["/* what?\n{a} */ ?", "/* what?\n{a} */ 1"];

        yield 'a dollar quote' => ['$$a?$$ || ?', '$$a?$$ || 1'];

        yield 'a tagged dollar quote over two lines' => ["\$t\$a?\n\$\$ ?\$t\$ || ?", "\$t\$a?\n\$\$ ?\$t\$ || 1"];

        yield 'a dollar sign inside a name' => ['price$usd$ > ? AND cost$usd$ > 0', 'price$usd$ > 1 AND cost$usd$ > 0'];
    }

    /**
     * A template whose text could end where the engines disagree, or whose placeholders and values
     * do not match, is refused.
     *
     * @param literal-string           $template
     * @param array<int|string, mixed> $values
     */
    #[DataProvider('refusals')]
    public function testAMismatchIsRefused(string $template, array $values, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Expression::sql($template, ...$values);
    }

    /**
     * Each refused template, its values, and the refusal.
     *
     * @return iterable<string, array{literal-string, array<int|string, mixed>, string}>
     */
    public static function refusals(): iterable
    {
        $quote = static fn (int $at): string => "The quote at offset {$at} of the template is never closed, or what it quotes holds a backslash, which MariaDB reads as an escape and PostgreSQL and SQLite do not: pass such text as a value.";

        yield 'a backslash in a string' => ["'a\\' = ?", [1], $quote(0)];

        yield 'a string never closed' => ['x = ? AND y = \'open', [1], $quote(14)];

        yield 'a backslash in a double-quoted name' => ['x = "a\"', [], $quote(4)];

        yield 'a backtick never closed' => ['x = `a', [], $quote(4)];

        yield 'a comment never closed' => ['x /* ?', [], 'The comment at offset 2 of the template is never closed.'];

        yield 'more placeholders than values' => ['? + ?', [1], 'The template has more ? placeholders than positional values (1).'];

        yield 'fewer placeholders than values' => ['?', [1, 2], 'The template has fewer ? placeholders (1) than positional values (2).'];

        yield 'a name with no value' => ['{a} + ?', [1], "The template's {a} has no value."];

        yield 'named values with no placeholder' => ['{a}', ['b' => 1, 'a' => 2, 'c' => 3], 'The template has no placeholder for {b}, {c}.'];
    }

    /** The parts are the template cut at its placeholders, with no empty text between two of them. */
    public function testThePartsAreTheTemplateCutAtItsPlaceholders(): void
    {
        $one = new Value(1);
        $tags = new ColumnReference('tags');

        $this->assertSame(['a = ', $one, ' AND ', $tags, ' ', '?', ' \'x\''], new Sql("a = ? AND {t} ?? 'x'", [$one, 't' => $tags])->parts);
        $this->assertSame([$one, $tags, '?'], new Sql('?{t}??', [$one, 't' => $tags])->parts);
        $this->assertSame([], new Sql('')->parts);
    }

    /** A line comment at the end of the template ends there, and what the statement writes next stays SQL. */
    public function testALineCommentAtTheEndEndsWithTheTemplate(): void
    {
        $this->assertSame("SELECT a -- note\n FROM `t` WHERE `b`", (string) Select::create()->select(Expression::sql('a -- note'))->from('t')->where(Expression::ref('b')));
        $this->assertSame(['a = ', '?', "\n-- note\n"], new Sql("a = ??\n-- note")->parts);
    }

    /** Positional values are taken in the order they were given, whatever their keys. */
    public function testPositionalValuesAreTakenInTheirOrder(): void
    {
        $this->assertSame('3 - 1', new Sql('? - ?', [5 => new Value(3), 2 => new Value(1)])->toSql(new DefaultDialect()));
    }

    public function testASelectBecomesASubqueryAndAParameterKeepsItsKey(): void
    {
        $fragment = Expression::sql('EXISTS ? AND {id} > 0', Select::create()->select('id')->from('t'), id: Expression::param('id', 5));
        $prepared = Select::create()->from('u')->where($fragment)->prepare(new DefaultDialect());

        $this->assertSame('SELECT * FROM `u` WHERE EXISTS (SELECT `id` FROM `t`) AND ? > 0', $prepared->sql);
        $this->assertSame([6], $prepared->bind('id', 6)->parameters);
    }

    public function testTheAliasIsKeptOnlyWhereTheFragmentIsProjected(): void
    {
        $fragment = Expression::sql('COUNT(*) + ?', 1)->as('n');

        $this->assertSame('SELECT COUNT(*) + 1 AS `n` FROM `t` WHERE COUNT(*) + 1', (string) Select::create()->select($fragment)->from('t')->where($fragment));
    }
}
