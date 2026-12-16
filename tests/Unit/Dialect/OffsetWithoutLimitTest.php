<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * An OFFSET given without a LIMIT, which SQLite and MariaDB parse only after one.
 *
 * Each dialect's unbounded LIMIT was executed when it was written (#54): SQLite 3.46 takes `-1`,
 * MariaDB 11.8 and 13.1 take the largest unsigned BIGINT, and PostgreSQL 17 takes the OFFSET alone
 * and rejects both of the others.
 *
 * @internal
 */
#[CoversClass(SelectRenderer::class)]
#[CoversClass(SetRenderer::class)]
#[CoversClass(Dialect::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresDialect::class)]
final class OffsetWithoutLimitTest extends TestCase
{
    /** @param Closure(): Dialect $dialect */
    #[DataProvider('dialectProvider')]
    public function testAnOffsetAloneRendersAfterTheDialectsUnboundedLimit(Closure $dialect, string $select, string $set): void
    {
        $this->assertSame($select, Select::create()->select('id')->from('t')->offset(5)->toSql($dialect()));
        $this->assertSame($set, self::union()->offset(5)->toSql($dialect()));
    }

    /** @return array<string, array{Closure(): Dialect, string, string}> */
    public static function dialectProvider(): array
    {
        $maxSelect = 'SELECT `id` FROM `t` LIMIT 18446744073709551615 OFFSET 5';
        $maxSet = '(SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`) LIMIT 18446744073709551615 OFFSET 5';
        $bareSelect = 'SELECT "id" FROM "t" OFFSET 5';
        $bareSet = '(SELECT "id" FROM "a") UNION (SELECT "id" FROM "b") OFFSET 5';

        return [
            'default' => [
                static fn (): Dialect => new DefaultDialect(),
                'SELECT `id` FROM `t` LIMIT -1 OFFSET 5',
                '(SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`) LIMIT -1 OFFSET 5',
            ],
            'SQLite' => [
                static fn (): Dialect => new SqliteDialect(),
                'SELECT `id` FROM `t` LIMIT -1 OFFSET 5',
                'SELECT `id` FROM `a` UNION SELECT `id` FROM `b` LIMIT -1 OFFSET 5',
            ],
            'MariaDB' => [static fn (): Dialect => new MariaDbDialect(), $maxSelect, $maxSet],
            'MariaDB 10.5' => [static fn (): Dialect => new MariaDb105Dialect(), $maxSelect, $maxSet],
            'PostgreSQL' => [static fn (): Dialect => new PostgresDialect(), $bareSelect, $bareSet],
            'PostgreSQL 15' => [static fn (): Dialect => new Postgres15Dialect(), $bareSelect, $bareSet],
        ];
    }

    public function testAGivenLimitIsKeptBeforeTheOffset(): void
    {
        $this->assertSame('SELECT `id` FROM `t` LIMIT 10 OFFSET 5', Select::create()->select('id')->from('t')->limit(10)->offset(5)->toSql(new MariaDbDialect()));
        $this->assertSame(
            '(SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`) LIMIT 10 OFFSET 5',
            self::union()->limit(10)->offset(5)->toSql(new MariaDbDialect())
        );
    }

    public function testNeitherRendersNoLimit(): void
    {
        $this->assertSame('SELECT `id` FROM `t`', Select::create()->select('id')->from('t')->toSql(new DefaultDialect()));
        $this->assertSame('(SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)', self::union()->toSql(new DefaultDialect()));
    }

    public function testALimitAloneTakesNoOffset(): void
    {
        $this->assertSame('SELECT `id` FROM `t` LIMIT 10', Select::create()->select('id')->from('t')->limit(10)->toSql(new DefaultDialect()));
        $this->assertSame('(SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`) LIMIT 10', self::union()->limit(10)->toSql(new DefaultDialect()));
    }

    /** Two selects joined by UNION. */
    private static function union(): Set
    {
        return Set::create(Select::create()->select('id')->from('a'))->union(Select::create()->select('id')->from('b'));
    }
}
