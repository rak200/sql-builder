<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\InsertRenderer as MariaDbInsertRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\InsertRenderer as SqliteInsertRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;

/**
 * @internal
 */
#[CoversClass(Insert::class)]
#[CoversClass(InsertRenderer::class)]
#[CoversClass(MariaDbInsertRenderer::class)]
#[CoversClass(SqliteInsertRenderer::class)]
final class DefaultValuesTest extends TestCase
{
    #[DataProvider('dialectProvider')]
    public function testARowOfDefaultsRendersOnEveryDialect(Dialect $dialect, string $expected): void
    {
        $insert = Insert::create()->into('events')->defaultValues();

        $this->assertTrue($insert->defaultValues);
        $this->assertSame($expected, $insert->toSql($dialect));
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function dialectProvider(): iterable
    {
        yield 'default' => [new DefaultDialect(), 'INSERT INTO `events` DEFAULT VALUES'];

        yield 'PostgreSQL' => [new PostgresDialect(), 'INSERT INTO "events" DEFAULT VALUES'];

        yield 'SQLite' => [new SqliteDialect(), 'INSERT INTO `events` DEFAULT VALUES'];

        yield 'MariaDB, which has no DEFAULT VALUES' => [new MariaDbDialect(), 'INSERT INTO `events` () VALUES ()'];
    }

    #[DataProvider('upsertProvider')]
    public function testARowOfDefaultsTakesAnUpsertAndReturning(Dialect $dialect, string $expected): void
    {
        $sql = Insert::create()->into('events')->defaultValues()->onConflict('id')->doNothing()->returning('id')->toSql($dialect);

        $this->assertSame($expected, $sql);
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function upsertProvider(): iterable
    {
        yield 'PostgreSQL' => [new PostgresDialect(), 'INSERT INTO "events" DEFAULT VALUES ON CONFLICT ("id") DO NOTHING RETURNING "id"'];

        yield 'MariaDB 10.5' => [new MariaDb105Dialect(), 'INSERT INTO `events` () VALUES () ON DUPLICATE KEY UPDATE `events`.`id` = `events`.`id` RETURNING `id`'];
    }

    public function testSqliteReturnsFromARowOfDefaults(): void
    {
        $this->assertSame(
            'INSERT INTO `events` DEFAULT VALUES RETURNING `id`',
            Insert::create()->into('events')->defaultValues()->returning('id')->toSql(new SqliteDialect())
        );
    }

    public function testSqliteRefusesAnUpsertAfterARowOfDefaults(): void
    {
        $insert = Insert::create()->into('events')->defaultValues()->onConflict('id')->doNothing();

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('SQLite does not support an upsert after DEFAULT VALUES.');

        $insert->toSql(new SqliteDialect());
    }

    /** @param Closure(): Insert $insert */
    #[DataProvider('mixedProvider')]
    public function testARowOfDefaultsStandsAlone(Closure $insert): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INSERT DEFAULT VALUES takes no columns, VALUES or SELECT.');

        $insert();
    }

    /** @return iterable<string, array{Closure(): Insert}> */
    public static function mixedProvider(): iterable
    {
        yield 'a column list, then defaults' => [static fn (): Insert => Insert::create()->columns('id')->defaultValues()];

        yield 'VALUES, then defaults' => [static fn (): Insert => Insert::create()->values(1)->defaultValues()];

        yield 'a SELECT, then defaults' => [static fn (): Insert => Insert::create()->select(Select::create()->from('staging'))->defaultValues()];

        yield 'defaults, then a column list' => [static fn (): Insert => Insert::create()->defaultValues()->columns('id')];

        yield 'defaults, then VALUES' => [static fn (): Insert => Insert::create()->defaultValues()->values(1)];

        yield 'defaults, then a SELECT' => [static fn (): Insert => Insert::create()->defaultValues()->select(Select::create()->from('staging'))];
    }

    public function testAnInsertWithNoRowsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INSERT requires VALUES, a SELECT source or DEFAULT VALUES.');

        (string) Insert::create()->into('events');
    }
}
