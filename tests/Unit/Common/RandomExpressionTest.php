<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Random;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\RandomExpressionRenderer as MariaDbRandomExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\RandomExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\RandomExpressionRenderer as SqliteRandomExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;

/**
 * A random number from 0 to 1 on every dialect (#79): SQLite's `RANDOM()` is a 64-bit integer, which
 * its dialect scales.
 *
 * @internal
 */
#[CoversClass(Expr::class)]
#[CoversClass(Random::class)]
#[CoversClass(RandomExpressionRenderer::class)]
#[CoversClass(MariaDbRandomExpressionRenderer::class)]
#[CoversClass(SqliteRandomExpressionRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class RandomExpressionTest extends TestCase
{
    #[DataProvider('spellings')]
    public function testEachDialectWritesTheNumberAsItsEngineDoes(Dialect $dialect, string $sql): void
    {
        $this->assertSame($sql, Expr::random()->toSql($dialect));
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function spellings(): iterable
    {
        yield 'default' => [new DefaultDialect(), 'RANDOM()'];

        yield 'MariaDB' => [new MariaDbDialect(), 'RAND()'];

        yield 'PostgreSQL' => [new PostgresDialect(), 'RANDOM()'];

        yield 'SQLite' => [new SqliteDialect(), '(ABS(RANDOM() % 9007199254740992) / 9007199254740992.0)'];
    }

    /** The alias renders where the number is projected, and not in the ORDER BY. */
    public function testTheAliasRendersWhereTheNumberIsProjected(): void
    {
        $random = Expr::random()->as('r');

        $this->assertSame('SELECT RAND() AS `r` FROM `t` ORDER BY RAND() ASC', Select::create()->select($random)->from('t')->orderBy($random)->toSql(new MariaDbDialect()));
    }
}
