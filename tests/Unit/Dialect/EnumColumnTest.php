<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Throwable;

/**
 * An `ENUM` and a `SET` column with the values each takes (#193), which MariaDB has and PostgreSQL and
 * SQLite refuse. What the MariaDB dialect writes and refuses was run on 10.4 to 13.1.
 *
 * @internal
 */
#[CoversClass(Column::class)]
#[CoversClass(DefaultDialect::class)]
#[CoversClass(Dialect::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class EnumColumnTest extends TestCase
{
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
            'an ENUM' => [
                static fn (): Column => Column::create('status', DataType::Enum)->values(['new', 'paid'])->nullable(false)->default('new'),
                "`status` ENUM('new', 'paid') NOT NULL DEFAULT 'new'",
            ],
            'a SET' => [
                static fn (): Column => Column::create('rights', DataType::Set)->values(['read', 'write']),
                "`rights` SET('read', 'write') NULL",
            ],
            'an ENUM given to the constructor' => [
                static fn (): Column => new Column('status', DataType::Enum, values: ['new']),
                "`status` ENUM('new') NULL",
            ],
            'a quote and a backslash in a value, escaped as in any string' => [
                static fn (): Column => Column::create('a', DataType::Enum)->values(["it's", 'b\c']),
                "`a` ENUM('it''s', 'b\\\\c') NULL",
            ],
            'values that differ in case, or as numbers read alike' => [
                static fn (): Column => Column::create('a', DataType::Enum)->values(['a', 'A', '1', '01', ''])->collation('utf8mb4_bin'),
                "`a` ENUM('a', 'A', '1', '01', '') COLLATE `utf8mb4_bin` NULL",
            ],
            'a character set and a collation, after the values' => [
                static fn (): Column => Column::create('a', DataType::Set)->values([' x'])->charset('ascii')->collation('ascii_bin'),
                "`a` SET(' x') CHARACTER SET `ascii` COLLATE `ascii_bin` NULL",
            ],
        ];
    }

    /**
     * @param Closure(): Column       $column
     * @param class-string<Throwable> $exception
     */
    #[DataProvider('refusedProvider')]
    public function testWhatNoColumnCanBeIsRefused(Closure $column, Dialect $dialect, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $column()->toSql($dialect);
    }

    /** @return iterable<string, array{Closure(): Column, Dialect, class-string<Throwable>, string}> */
    public static function refusedProvider(): iterable
    {
        $enum = static fn (string ...$values): Column => Column::create('a', DataType::Enum)->values(array_values($values));

        foreach (['MariaDB' => new MariaDbDialect(), 'the default dialect' => new DefaultDialect()] as $name => $dialect) {
            yield "no values on {$name}" => [static fn (): Column => $enum(), $dialect, InvalidArgumentException::class, 'a is ENUM and has no values; give it some with values().'];

            yield "a value twice on {$name}" => [static fn (): Column => $enum('x', 'y', 'x'), $dialect, InvalidArgumentException::class, 'a is given a value twice in values().'];

            yield "a length on {$name}" => [static fn (): Column => $enum('x')->length(5), $dialect, InvalidArgumentException::class, 'ENUM takes values and no length; drop the length of a.'];

            yield "a scale on {$name}" => [static fn (): Column => new Column('a', DataType::Set, scale: 2, values: ['x']), $dialect, InvalidArgumentException::class, 'SET takes values and no length; drop the length of a.'];
        }

        foreach (['MariaDB' => new MariaDbDialect(), 'PostgreSQL' => new PostgresDialect(), 'SQLite' => new SqliteDialect()] as $name => $dialect) {
            yield "values on another type on {$name}" => [static fn (): Column => Column::create('a', DataType::Text)->values(['x']), $dialect, InvalidArgumentException::class, 'Values go on an ENUM or a SET column alone, and a is TEXT.'];
        }

        yield 'a value that ends with a space on MariaDB' => [static fn (): Column => $enum('x', 'y '), new MariaDbDialect(), UnsupportedFeatureException::class, "MariaDB drops the spaces a value of ENUM ends with; drop them from 'y ' in a."];
    }

    /** The whole message, as PostgreSQL's dialect would refuse the values as a length, in other words, if it got that far. */
    #[DataProvider('absentProvider')]
    public function testAnEngineWithoutTheTypeNamesTheWayOut(DataType $type, Dialect $dialect, string $message): void
    {
        try {
            Column::create('status', $type)->values(['x'])->toSql($dialect);
            $this->fail('The type was rendered.');
        } catch (UnsupportedFeatureException $refusal) {
            $this->assertSame($message, $refusal->getMessage());
        }
    }

    /** @return iterable<string, array{DataType, Dialect, string}> */
    public static function absentProvider(): iterable
    {
        yield 'ENUM on PostgreSQL' => [DataType::Enum, new PostgresDialect(), "PostgreSQL has no ENUM in a column's definition; name a type for status with enumType(), or make it a VARCHAR, and give the table a Check of its values."];

        yield 'SET on PostgreSQL' => [DataType::Set, new PostgresDialect(), "PostgreSQL has no SET in a column's definition; make status a VARCHAR, and give the table a Check of its values."];

        foreach ([DataType::Enum, DataType::Set] as $type) {
            yield "{$type->value} on SQLite" => [$type, new SqliteDialect(), "SQLite has no {$type->value}; make status a VARCHAR, and give the table a Check of its values."];
        }
    }

    /** One definition serves an engine that keeps the values in the column and one that keeps them in a type (#198). */
    public function testAColumnThatNamesItsTypeIsOneDefinitionForEachEngine(): void
    {
        $column = Column::create('status', DataType::Enum)->values(['new', 'paid'])->enumType('app.order_status')->nullable(false)->default('new');

        $this->assertSame('"status" "app"."order_status" NOT NULL DEFAULT \'new\'', $column->toSql(new PostgresDialect()));
        $this->assertSame("`status` ENUM('new', 'paid') NOT NULL DEFAULT 'new'", $column->toSql(new MariaDbDialect()));
        $this->assertSame("`status` `app`.`order_status` NOT NULL DEFAULT 'new'", (string) $column);
        $this->assertSame('app.order_status', $column->enumType);
        $this->assertSame('"a" "t" NULL', new Column('a', DataType::Enum, enumType: 't')->toSql(new PostgresDialect()));
        $this->assertSame("`status` ENUM('new', 'paid') NOT NULL DEFAULT 'new'", (string) $column->enumType(null));
    }

    /**
     * @param Closure(): Column       $column
     * @param class-string<Throwable> $exception
     */
    #[DataProvider('unnamedProvider')]
    public function testANamedTypeTakesNothingItsEngineHasNotOnOne(Closure $column, Dialect $dialect, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $column()->toSql($dialect);
    }

    /** @return iterable<string, array{Closure(): Column, Dialect, class-string<Throwable>, string}> */
    public static function unnamedProvider(): iterable
    {
        $named = static fn (DataType $type = DataType::Enum): Column => Column::create('a', $type)->enumType('t');

        foreach (['the default dialect' => new DefaultDialect(), 'MariaDB' => new MariaDbDialect(), 'PostgreSQL' => new PostgresDialect()] as $name => $dialect) {
            yield "a SET on {$name}" => [static fn (): Column => $named(DataType::Set)->values(['x']), $dialect, InvalidArgumentException::class, 'An enumerated type goes on an ENUM column alone, and a is SET.'];
        }

        foreach (['the default dialect' => new DefaultDialect(), 'PostgreSQL' => new PostgresDialect()] as $name => $dialect) {
            yield "a length on {$name}" => [static fn (): Column => $named()->length(5), $dialect, InvalidArgumentException::class, 'An enumerated type takes no length; drop the length of a.'];

            yield "a scale on {$name}" => [static fn (): Column => new Column('a', DataType::Enum, scale: 2, enumType: 't'), $dialect, InvalidArgumentException::class, 'An enumerated type takes no length; drop the length of a.'];
        }

        yield 'another type on SQLite' => [static fn (): Column => $named(DataType::Text), new SqliteDialect(), InvalidArgumentException::class, 'An enumerated type goes on an ENUM column alone, and a is TEXT.'];

        yield 'no values on MariaDB' => [static fn (): Column => $named(), new MariaDbDialect(), InvalidArgumentException::class, 'a is ENUM and has no values; give it some with values().'];

        yield 'a collation on PostgreSQL' => [static fn (): Column => $named()->collation('C'), new PostgresDialect(), UnsupportedFeatureException::class, 'PostgreSQL sorts an enumerated type by the order of its values, and takes no collation on one; drop collation() from a.'];
    }

    public function testTheDefaultDialectKeepsAValueThatEndsWithASpace(): void
    {
        $this->assertSame("`a` ENUM('x ') NULL", (string) Column::create('a', DataType::Enum)->values(['x ']));
    }

    /** The order is what the column sorts by, so a list in another one is a change, and its reverse puts it back. */
    public function testADiffSeesAValueAddedAndAnotherOrder(): void
    {
        $table = static fn (string ...$values): Table => Table::create('t')->column(Column::create('a', DataType::Enum)->values(array_values($values)));

        $added = Schema::diff($table('x', 'y'), $table('x', 'y', 'z'));
        $this->assertSame("ALTER TABLE `t` MODIFY COLUMN `a` ENUM('x', 'y', 'z') NULL", $added->toSql(new MariaDbDialect()));
        $this->assertSame("ALTER TABLE `t` MODIFY COLUMN `a` ENUM('x', 'y') NULL", $added->reverse()->toSql(new MariaDbDialect()));
        $this->assertSame("ALTER TABLE `t` MODIFY COLUMN `a` ENUM('y', 'x') NULL", Schema::diff($table('x', 'y'), $table('y', 'x'))->toSql(new MariaDbDialect()));
    }

    /** The values are in the type on PostgreSQL, so a diff of a column that names its type still changes them on MariaDB. */
    public function testADiffSeesAValueAddedToAColumnThatNamesItsType(): void
    {
        $table = static fn (string ...$values): Table => Table::create('t')->column(Column::create('a', DataType::Enum)->values(array_values($values))->enumType('e'));

        $added = Schema::diff($table('x'), $table('x', 'y'));
        $this->assertSame("ALTER TABLE `t` MODIFY COLUMN `a` ENUM('x', 'y') NULL", $added->toSql(new MariaDbDialect()));
        $this->assertSame('ALTER TABLE "t" ALTER COLUMN "a" DROP NOT NULL, ALTER COLUMN "a" DROP DEFAULT', $added->toSql(new PostgresDialect()));
    }
}
