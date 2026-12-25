<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ColumnRenderer as MariaDbColumnRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\ColumnRenderer as PostgresColumnRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\TableRenderer as PostgresTableRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\ColumnRenderer as SqliteColumnRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Throwable;

/**
 * The attributes of a column that MariaDB keeps in its definition (#191): `UNSIGNED`, a character set, a
 * collation and `ON UPDATE CURRENT_TIMESTAMP`, on the dialects that have each and those that refuse it.
 *
 * Each form was executed against MariaDB 10.4 to 13.1, PostgreSQL 14 and 19 and SQLite 3.46.
 *
 * @internal
 */
#[CoversClass(Column::class)]
#[CoversClass(ColumnRenderer::class)]
#[CoversClass(DefaultDialect::class)]
#[CoversClass(Dialect::class)]
#[CoversClass(MariaDbColumnRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresColumnRenderer::class)]
#[CoversClass(PostgresDialect::class)]
#[CoversClass(PostgresTableRenderer::class)]
#[CoversClass(SqliteColumnRenderer::class)]
#[CoversClass(SqliteDialect::class)]
final class ColumnAttributesTest extends TestCase
{
    public function testAColumnHasNoneUntilItIsGivenOne(): void
    {
        $column = Column::create('a', DataType::Int);

        $this->assertFalse($column->unsigned);
        $this->assertNull($column->charset);
        $this->assertNull($column->collation);
        $this->assertFalse($column->onUpdateCurrentTimestamp);
    }

    public function testEachIsTakenOffAgain(): void
    {
        $this->assertSame('`a` INT NULL', (string) Column::create('a', DataType::Int)->unsigned()->unsigned(false));
        $this->assertSame('`a` TEXT NULL', (string) Column::create('a', DataType::Text)->charset('ascii')->collation('ascii_bin')->charset(null)->collation(null));
        $this->assertSame('`a` DATETIME NULL', (string) Column::create('a', DataType::DateTime)->onUpdateCurrentTimestamp()->onUpdateCurrentTimestamp(false));
    }

    public function testTheConstructorTakesEach(): void
    {
        $this->assertSame('`a` INT UNSIGNED NULL', (string) new Column('a', DataType::Int, unsigned: true));
        $this->assertSame('`a` TEXT CHARACTER SET `ascii` COLLATE `ascii_bin` NULL', (string) new Column('a', DataType::Text, charset: 'ascii', collation: 'ascii_bin'));
        $this->assertSame('`a` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP', (string) new Column('a', DataType::DateTime, onUpdateCurrentTimestamp: true));
    }

    /** @param Closure(): Column $column */
    #[DataProvider('renderedProvider')]
    public function testMariaDbAndTheDefaultRenderEach(Closure $column, string $sql): void
    {
        $this->assertSame($sql, $column()->toSql(new MariaDbDialect()));
        $this->assertSame($sql, $column()->toSql(new DefaultDialect()));
    }

    /** @return array<string, array{Closure(): Column, string}> */
    public static function renderedProvider(): array
    {
        return [
            'an unsigned key' => [
                static fn (): Column => Column::create('id', DataType::BigInt)->unsigned()->autoIncrement()->primaryKey(),
                '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
            ],
            'an unsigned decimal, after its size' => [
                static fn (): Column => Column::create('price', DataType::Decimal)->precision(10, 2)->unsigned()->default(0),
                '`price` DECIMAL(10,2) UNSIGNED NULL DEFAULT 0',
            ],
            'a character set and a collation' => [
                static fn (): Column => Column::create('code', DataType::VarChar)->length(20)->charset('ascii')->collation('ascii_bin')->nullable(false),
                '`code` VARCHAR(20) CHARACTER SET `ascii` COLLATE `ascii_bin` NOT NULL',
            ],
            'a character set alone' => [
                static fn (): Column => Column::create('code', DataType::Char)->length(2)->charset('ascii'),
                '`code` CHAR(2) CHARACTER SET `ascii` NULL',
            ],
            'a collation alone' => [
                static fn (): Column => Column::create('code', DataType::LongText)->collation('ascii_bin'),
                '`code` LONGTEXT COLLATE `ascii_bin` NULL',
            ],
            'a quote in either name, which stays in it' => [
                static fn (): Column => Column::create('code', DataType::Text)->charset('a`b')->collation('c`d'),
                '`code` TEXT CHARACTER SET `a``b` COLLATE `c``d` NULL',
            ],
            'ON UPDATE, after the default and before the comment' => [
                static fn (): Column => Column::create('at', DataType::DateTime)->default(Expr::raw('CURRENT_TIMESTAMP'))->onUpdateCurrentTimestamp()->comment('x'),
                "`at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT 'x'",
            ],
            'ON UPDATE, with the precision of its column' => [
                static fn (): Column => Column::create('at', DataType::Timestamp)->precision(3)->onUpdateCurrentTimestamp(),
                '`at` TIMESTAMP(3) NULL ON UPDATE CURRENT_TIMESTAMP(3)',
            ],
        ];
    }

    public function testAPointInTimeSetsItselfOnMariaDb(): void
    {
        $this->assertSame(
            '`at` TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP',
            Column::create('at', DataType::TimestampTz)->onUpdateCurrentTimestamp()->toSql(new MariaDbDialect())
        );
    }

    #[DataProvider('typeProvider')]
    public function testEachGoesOnTheTypesThatHaveIt(DataType $type, bool $number, bool $text, bool $time): void
    {
        $column = static fn (): Column => Column::create('a', $type)->values(in_array($type, [DataType::Enum, DataType::Set], true) ? ['x'] : []);

        $this->assertSame($number, self::renders($column()->unsigned()));
        $this->assertSame($text, self::renders($column()->charset('ascii')));
        $this->assertSame($text, self::renders($column()->collation('ascii_bin')));
        $this->assertSame($time, self::renders($column()->onUpdateCurrentTimestamp()));
    }

    /** @return iterable<string, array{DataType, bool, bool, bool}> */
    public static function typeProvider(): iterable
    {
        foreach (DataType::cases() as $type) {
            yield $type->name => [
                $type,
                in_array($type->name, ['TinyInt', 'SmallInt', 'MediumInt', 'Int', 'BigInt', 'Decimal', 'Float', 'Double'], true),
                in_array($type->name, ['Char', 'VarChar', 'TinyText', 'Text', 'MediumText', 'LongText', 'Enum', 'Set'], true),
                in_array($type->name, ['DateTime', 'Timestamp', 'TimestampTz'], true),
            ];
        }
    }

    /**
     * @param Closure(): Column       $column
     * @param class-string<Throwable> $exception
     */
    #[DataProvider('refusedProvider')]
    public function testWhatADialectHasNoFormOfIsRefused(Closure $column, Dialect $dialect, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $column()->toSql($dialect);
    }

    /** @return array<string, array{Closure(): Column, Dialect, class-string<Throwable>, string}> */
    public static function refusedProvider(): array
    {
        $unsigned = static fn (): Column => Column::create('n', DataType::Int)->unsigned();
        $charset = static fn (): Column => Column::create('c', DataType::Text)->charset('ascii');
        $onUpdate = static fn (): Column => Column::create('at', DataType::Timestamp)->onUpdateCurrentTimestamp();

        return [
            'UNSIGNED on a year' => [static fn (): Column => Column::create('y', DataType::Year)->unsigned(), new MariaDbDialect(), InvalidArgumentException::class, 'UNSIGNED goes on a number alone, and y is YEAR.'],
            'a collation on a number' => [static fn (): Column => Column::create('n', DataType::Int)->collation('ascii_bin'), new MariaDbDialect(), InvalidArgumentException::class, 'A character set and a collation go on a text column alone, and n is INT.'],
            'a collation on JSONB, which MariaDB names itself' => [static fn (): Column => Column::create('j', DataType::Jsonb)->collation('ascii_bin'), new MariaDbDialect(), InvalidArgumentException::class, 'A character set and a collation go on a text column alone, and j is JSONB.'],
            'ON UPDATE on a date' => [static fn (): Column => Column::create('d', DataType::Date)->onUpdateCurrentTimestamp(), new MariaDbDialect(), InvalidArgumentException::class, 'ON UPDATE CURRENT_TIMESTAMP goes on a date and time alone, and d is DATE.'],
            'ON UPDATE on a generated column' => [static fn (): Column => $onUpdate()->generatedAs(Expr::ref('a')), new MariaDbDialect(), InvalidArgumentException::class, 'A generated column takes no ON UPDATE; drop onUpdateCurrentTimestamp() or generatedAs() from at.'],
            'UNSIGNED on PostgreSQL' => [$unsigned, new PostgresDialect(), UnsupportedFeatureException::class, 'PostgreSQL has no unsigned number; drop unsigned() from n, and give it a larger type or a Check.'],
            'a character set on PostgreSQL' => [$charset, new PostgresDialect(), UnsupportedFeatureException::class, 'PostgreSQL has one character set for the whole database; drop charset() from c.'],
            'a collation on a number on PostgreSQL' => [static fn (): Column => Column::create('n', DataType::Int)->collation('C'), new PostgresDialect(), InvalidArgumentException::class, 'A character set and a collation go on a text column alone, and n is INT.'],
            'ON UPDATE on PostgreSQL' => [$onUpdate, new PostgresDialect(), UnsupportedFeatureException::class, 'PostgreSQL has no ON UPDATE CURRENT_TIMESTAMP; drop onUpdateCurrentTimestamp() from at, and set it in the UPDATE or in a trigger.'],
            'UNSIGNED on SQLite' => [$unsigned, new SqliteDialect(), UnsupportedFeatureException::class, 'SQLite has no unsigned number, and would store a negative one in n; drop unsigned(), and give the table a Check.'],
            'UNSIGNED on an auto-increment key on SQLite' => [static fn (): Column => $unsigned()->autoIncrement()->primaryKey(), new SqliteDialect(), UnsupportedFeatureException::class, 'SQLite has no unsigned number, and would store a negative one in n; drop unsigned(), and give the table a Check.'],
            'a character set on SQLite' => [$charset, new SqliteDialect(), UnsupportedFeatureException::class, 'SQLite has one character set for the whole database; drop charset() from c.'],
            'ON UPDATE on SQLite' => [$onUpdate, new SqliteDialect(), UnsupportedFeatureException::class, 'SQLite has no ON UPDATE CURRENT_TIMESTAMP; drop onUpdateCurrentTimestamp() from at, and set it in the UPDATE or in a trigger.'],
        ];
    }

    /** PostgreSQL keeps a collation in a schema, so a dot parts the two, and an escaped one is part of the name. */
    public function testPostgresAndSqliteTakeACollation(): void
    {
        $code = static fn (string $collation): Column => Column::create('code', DataType::VarChar)->length(20)->collation($collation);

        $this->assertSame('"code" VARCHAR(20) COLLATE "C" NULL', $code('C')->toSql(new PostgresDialect()));
        $this->assertSame('"code" VARCHAR(20) COLLATE "pg_catalog"."C" NULL', $code('pg_catalog.C')->toSql(new PostgresDialect()));
        $this->assertSame('"code" VARCHAR(20) COLLATE "en_US.utf8" NULL', $code(Name::escape('en_US.utf8'))->toSql(new PostgresDialect()));
        $this->assertSame('"body" TEXT COLLATE "C" NULL', Column::create('body', DataType::LongText)->collation('C')->toSql(new PostgresDialect()));
        $this->assertSame('`code` VARCHAR(20) COLLATE `NOCASE` NULL', $code('NOCASE')->toSql(new SqliteDialect()));
    }

    /** What #191 measured: a change that restates what the column has leaves it there. */
    public function testMariaDbRestatesEachInAChange(): void
    {
        $this->assertSame(
            'ALTER TABLE `t` MODIFY COLUMN `n` INT UNSIGNED NULL, MODIFY COLUMN `code` VARCHAR(20) CHARACTER SET `ascii` COLLATE `ascii_bin` NULL, MODIFY COLUMN `at` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP',
            Table::alter('t')
                ->modifyColumn(Column::create('n', DataType::Int)->unsigned())
                ->modifyColumn(Column::create('code', DataType::VarChar)->length(20)->charset('ascii')->collation('ascii_bin'))
                ->modifyColumn(Column::create('at', DataType::DateTime)->onUpdateCurrentTimestamp())
                ->toSql(new MariaDbDialect())
        );
    }

    /** A type and its collation change together, and are left out together where both stay. */
    public function testPostgresChangesACollationWithItsType(): void
    {
        $code = static fn (?string $collation): Column => Column::create('code', DataType::VarChar)->length(20)->collation($collation);
        $rest = 'ALTER COLUMN "code" DROP NOT NULL, ALTER COLUMN "code" DROP DEFAULT';
        $change = static fn (?string $is, ?string $was): string => Table::alter('t')->modifyColumn($code($is), from: $code($was))->toSql(new PostgresDialect());

        $this->assertSame("ALTER TABLE \"t\" {$rest}", $change('C', 'C'));
        $this->assertSame("ALTER TABLE \"t\" ALTER COLUMN \"code\" TYPE VARCHAR(20) COLLATE \"C\", {$rest}", $change('C', null));
        $this->assertSame("ALTER TABLE \"t\" ALTER COLUMN \"code\" TYPE VARCHAR(20), {$rest}", $change(null, 'C'));
    }

    public function testPostgresRefusesOnUpdateInAChange(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL has no ON UPDATE CURRENT_TIMESTAMP; drop onUpdateCurrentTimestamp() from at, and set it in the UPDATE or in a trigger.');

        Table::alter('t')->modifyColumn(Column::create('at', DataType::Timestamp)->onUpdateCurrentTimestamp())->toSql(new PostgresDialect());
    }

    /** A diff finds a difference in each attribute, and its reverse puts back what the column had. */
    public function testADiffChangesAColumnThatDiffersInOneAlone(): void
    {
        $table = static fn (Column ...$columns): Table => Table::create('t')->columns(...array_values($columns));
        $diff = Schema::diff(
            $table(Column::create('n', DataType::Int), Column::create('code', DataType::Text)->charset('ascii'), Column::create('at', DataType::DateTime)),
            $table(Column::create('n', DataType::Int)->unsigned(), Column::create('code', DataType::Text)->charset('ascii')->collation('ascii_bin'), Column::create('at', DataType::DateTime)->onUpdateCurrentTimestamp())
        );

        $this->assertSame(
            'ALTER TABLE `t` MODIFY COLUMN `n` INT UNSIGNED NULL, MODIFY COLUMN `code` TEXT CHARACTER SET `ascii` COLLATE `ascii_bin` NULL, MODIFY COLUMN `at` DATETIME NULL ON UPDATE CURRENT_TIMESTAMP',
            $diff->toSql(new MariaDbDialect())
        );
        $this->assertSame(
            'ALTER TABLE `t` MODIFY COLUMN `at` DATETIME NULL, MODIFY COLUMN `code` TEXT CHARACTER SET `ascii` NULL, MODIFY COLUMN `n` INT NULL',
            $diff->reverse()->toSql(new MariaDbDialect())
        );
    }

    /** Whether MariaDB's dialect renders the column, rather than refusing it. */
    private static function renders(Column $column): bool
    {
        try {
            $column->toSql(new MariaDbDialect());
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }
}
