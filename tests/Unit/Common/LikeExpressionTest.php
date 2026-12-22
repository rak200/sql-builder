<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Like;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\LikeExpressionRenderer as PostgresLikeExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\LikeExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;

/**
 * The LIKE helpers: text matched as it was typed, and a pattern matched regardless of case (#78).
 *
 * @internal
 */
#[CoversClass(Expression::class)]
#[CoversClass(Like::class)]
#[CoversClass(LikeExpressionRenderer::class)]
#[CoversClass(PostgresLikeExpressionRenderer::class)]
#[CoversClass(PostgresDialect::class)]
final class LikeExpressionTest extends TestCase
{
    /**
     * Each wildcard of the text, and the escape character, matches itself, and nothing else changes.
     *
     * @param Closure(string): Like $search
     */
    #[DataProvider('searches')]
    public function testTheTextBindsAsAPatternThatMatchesItAndNothingElse(Closure $search, string $pattern): void
    {
        $prepared = Select::create()->select('id')->from('t')->where($search('50%_off!ok'))->prepare(new DefaultDialect());

        $this->assertSame("SELECT `id` FROM `t` WHERE (`name` LIKE ? ESCAPE '!')", $prepared->sql);
        $this->assertSame([$pattern], $prepared->parameters);
    }

    /**
     * Each helper, with where it puts the wildcard around the escaped text.
     *
     * @return iterable<string, array{Closure(string): Like, string}>
     */
    public static function searches(): iterable
    {
        yield 'contains' => [static fn (string $text): Like => Expression::contains('name', $text), '%50!%!_off!!ok%'];

        yield 'startsWith' => [static fn (string $text): Like => Expression::startsWith('name', $text), '50!%!_off!!ok%'];

        yield 'endsWith' => [static fn (string $text): Like => Expression::endsWith('name', $text), '%50!%!_off!!ok'];
    }

    public function testTextWithoutAWildcardIsLeftAsItIs(): void
    {
        $this->assertSame("(`name` LIKE '%café%' ESCAPE '!')", Expression::contains('name', 'café')->toSql(new DefaultDialect()));
    }

    public function testAnEmptyTextMatchesAnyValue(): void
    {
        $this->assertSame("(`name` LIKE '%%' ESCAPE '!')", Expression::contains('name', '')->toSql(new DefaultDialect()));
    }

    /**
     * Ignoring case: `ILIKE` on PostgreSQL, both sides lowered on every other dialect.
     *
     * @param Closure(): Like $match
     */
    #[DataProvider('caseInsensitive')]
    public function testAMatchThatIgnoresCaseIsSpelledByTheDialect(Closure $match, Dialect $dialect, string $sql): void
    {
        $this->assertSame($sql, $match()->toSql($dialect));
    }

    /**
     * Each helper ignoring case, on each dialect.
     *
     * @return iterable<string, array{Closure(): Like, Dialect, string}>
     */
    public static function caseInsensitive(): iterable
    {
        $contains = static fn (): Like => Expression::contains('name', 'Ab', caseInsensitive: true);
        $ilike = static fn (): Like => Expression::ilike('name', 'A_b%');

        yield 'contains, default' => [$contains, new DefaultDialect(), "(LOWER(`name`) LIKE LOWER('%Ab%') ESCAPE '!')"];

        yield 'contains, MariaDB' => [$contains, new MariaDbDialect(), "(LOWER(`name`) LIKE LOWER('%Ab%') ESCAPE '!')"];

        yield 'contains, SQLite' => [$contains, new SqliteDialect(), "(LOWER(`name`) LIKE LOWER('%Ab%') ESCAPE '!')"];

        yield 'contains, PostgreSQL' => [$contains, new PostgresDialect(), "(\"name\" ILIKE '%Ab%' ESCAPE '!')"];

        yield 'startsWith, PostgreSQL' => [static fn (): Like => Expression::startsWith('name', 'Ab', caseInsensitive: true), new PostgresDialect(), "(\"name\" ILIKE 'Ab%' ESCAPE '!')"];

        yield 'endsWith, PostgreSQL' => [static fn (): Like => Expression::endsWith('name', 'Ab', caseInsensitive: true), new PostgresDialect(), "(\"name\" ILIKE '%Ab' ESCAPE '!')"];

        yield 'ilike, default' => [$ilike, new DefaultDialect(), "(LOWER(`name`) LIKE LOWER('A_b%'))"];

        yield 'ilike, PostgreSQL' => [$ilike, new PostgresDialect(), "(\"name\" ILIKE 'A_b%')"];
    }

    public function testPostgresKeepsLikeWhereTheMatchKeepsCase(): void
    {
        $this->assertSame("(\"name\" LIKE '%Ab%' ESCAPE '!')", Expression::contains('name', 'Ab')->toSql(new PostgresDialect()));
    }

    public function testIlikeKeepsTheWildcardsOfItsPatternAndNamesNoEscape(): void
    {
        $like = Expression::ilike('name', 'a%');

        $this->assertTrue($like->caseInsensitive);
        $this->assertNull($like->escape);
    }

    public function testAHelperTakesAnExpressionAsItsColumn(): void
    {
        $this->assertSame(
            "(LOWER(`u`.`name`) LIKE LOWER('a%') ESCAPE '!')",
            Expression::startsWith(Expression::ref('u.name'), 'a', caseInsensitive: true)->toSql(new SqliteDialect())
        );
    }

    public function testIlikeTakesAnExpressionAsItsPattern(): void
    {
        $this->assertSame('(LOWER(`name`) LIKE LOWER(`other`))', Expression::ilike('name', Expression::ref('other'))->toSql(new DefaultDialect()));
    }

    public function testTheSubjectBindsBeforeThePattern(): void
    {
        $prepared = Select::create()->select('id')->from('t')
            ->where(new Like(new Value('subject'), new Value('pattern'), caseInsensitive: true))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame('SELECT `id` FROM `t` WHERE (LOWER(?) LIKE LOWER(?))', $prepared->sql);
        $this->assertSame(['subject', 'pattern'], $prepared->parameters);
    }

    public function testTheEscapeCharacterIsQuotedByTheDialect(): void
    {
        $like = new Like(Expression::ref('name'), new Value('a\%'), escape: '\\');

        $this->assertSame("(`name` LIKE 'a\\\\%' ESCAPE '\\\\')", $like->toSql(new MariaDbDialect()));
        $this->assertSame("(\"name\" LIKE 'a\\%' ESCAPE '\\')", $like->toSql(new PostgresDialect()));
    }

    public function testAMatchKeepsItsAliasOnlyWhereItIsProjected(): void
    {
        $match = Expression::contains('name', 'a')->as('hit');

        $this->assertSame(
            "SELECT (`name` LIKE '%a%' ESCAPE '!') AS `hit` FROM `t` WHERE (`name` LIKE '%a%' ESCAPE '!')",
            Select::create()->select($match)->from('t')->where($match)->toSql(new DefaultDialect())
        );
    }

    /** An escape character that is not one character, or that LOWER() would change in the pattern. */
    #[DataProvider('badEscapes')]
    public function testTheEscapeCharacterIsOneCharacterThatIsNotALetter(string $escape): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("A LIKE escape character is one character that is not a letter, which LOWER() would change in the pattern; got '{$escape}'.");

        new Like(Expression::ref('name'), new Value('a'), escape: $escape);
    }

    /** @return iterable<string, array{string}> */
    public static function badEscapes(): iterable
    {
        yield 'none' => [''];

        yield 'two' => ['!!'];

        yield 'a letter' => ['X'];

        yield 'a letter outside ASCII' => ['é'];

        yield 'one before a newline' => ["!\n"];
    }

    /** A character that is not a letter, outside ASCII too, is an escape character. */
    #[DataProvider('goodEscapes')]
    public function testAnyOtherCharacterIsAnEscapeCharacter(string $escape): void
    {
        $this->assertSame($escape, new Like(Expression::ref('name'), new Value('a'), escape: $escape)->escape);
    }

    /** @return iterable<string, array{string}> */
    public static function goodEscapes(): iterable
    {
        yield 'punctuation' => ['#'];

        yield 'a digit' => ['1'];

        yield 'outside ASCII' => ['§'];
    }
}
