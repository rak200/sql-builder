<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\AlterAlgorithm;
use Rak200\SqlBuilder\Ddl\Enum\AlterLock;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\ColumnRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\IndexRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer as BaseColumnRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer as BaseTableRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * DDL in PostgreSQL's own terms: its type names, identity columns, ALTER COLUMN, a sequence's
 * cache, and a rename in a statement of its own.
 *
 * Each form was executed against PostgreSQL 17 when it was written (#50, #112, #116), and the forms
 * it replaces were rejected there: `AUTO_INCREMENT`, `DATETIME`, `DOUBLE`, `BLOB`, `INT(11)`,
 * `TEXT(10)`, `MODIFY COLUMN`, `NO CACHE` and a `RENAME` beside another operation.
 *
 * @internal
 */
#[CoversClass(PostgresDialect::class)]
#[CoversClass(ColumnRenderer::class)]
#[CoversClass(IndexRenderer::class)]
#[CoversClass(SequenceRenderer::class)]
#[CoversClass(TableRenderer::class)]
#[CoversClass(BaseColumnRenderer::class)]
#[CoversClass(BaseTableRenderer::class)]
#[CoversClass(Dialect::class)]
final class PostgresDdlTest extends TestCase
{
    #[DataProvider('typeProvider')]
    public function testEachTypeTakesPostgresName(DataType $type, string $postgres): void
    {
        $this->assertSame("\"c\" {$postgres} NULL", Column::create('c', $type)->toSql(new PostgresDialect()));
    }

    /** @return array<string, array{DataType, string}> */
    public static function typeProvider(): array
    {
        return [
            'TINYINT' => [DataType::TinyInt, 'SMALLINT'],
            'SMALLINT' => [DataType::SmallInt, 'SMALLINT'],
            'MEDIUMINT' => [DataType::MediumInt, 'INT'],
            'INT' => [DataType::Int, 'INT'],
            'BIGINT' => [DataType::BigInt, 'BIGINT'],
            'FLOAT' => [DataType::Float, 'REAL'],
            'DOUBLE' => [DataType::Double, 'DOUBLE PRECISION'],
            'DECIMAL' => [DataType::Decimal, 'DECIMAL'],
            'CHAR' => [DataType::Char, 'CHAR'],
            'VARCHAR' => [DataType::VarChar, 'VARCHAR'],
            'TINYTEXT' => [DataType::TinyText, 'TEXT'],
            'TEXT' => [DataType::Text, 'TEXT'],
            'MEDIUMTEXT' => [DataType::MediumText, 'TEXT'],
            'LONGTEXT' => [DataType::LongText, 'TEXT'],
            'TINYBLOB' => [DataType::TinyBlob, 'BYTEA'],
            'BLOB' => [DataType::Blob, 'BYTEA'],
            'MEDIUMBLOB' => [DataType::MediumBlob, 'BYTEA'],
            'LONGBLOB' => [DataType::LongBlob, 'BYTEA'],
            'DATE' => [DataType::Date, 'DATE'],
            'TIME' => [DataType::Time, 'TIME'],
            'DATETIME' => [DataType::DateTime, 'TIMESTAMP'],
            'TIMESTAMP' => [DataType::Timestamp, 'TIMESTAMP'],
            'TIMESTAMPTZ' => [DataType::TimestampTz, 'TIMESTAMPTZ'],
            'YEAR' => [DataType::Year, 'SMALLINT'],
            'BOOLEAN' => [DataType::Boolean, 'BOOLEAN'],
            'JSON' => [DataType::Json, 'JSON'],
            'JSONB' => [DataType::Jsonb, 'JSONB'],
            'UUID' => [DataType::Uuid, 'UUID'],
        ];
    }

    #[DataProvider('sizedProvider')]
    public function testALengthRendersWherePostgresTakesOne(DataType $type, string $postgres): void
    {
        $this->assertSame("\"c\" {$postgres} NULL", Column::create('c', $type)->length(6)->toSql(new PostgresDialect()));
    }

    /** @return array<string, array{DataType, string}> */
    public static function sizedProvider(): array
    {
        return [
            'CHAR' => [DataType::Char, 'CHAR(6)'],
            'VARCHAR' => [DataType::VarChar, 'VARCHAR(6)'],
            'DECIMAL' => [DataType::Decimal, 'DECIMAL(6)'],
            'TIME' => [DataType::Time, 'TIME(6)'],
            'TIMESTAMP' => [DataType::Timestamp, 'TIMESTAMP(6)'],
            'TIMESTAMPTZ' => [DataType::TimestampTz, 'TIMESTAMPTZ(6)'],
            'DATETIME' => [DataType::DateTime, 'TIMESTAMP(6)'],
        ];
    }

    /** `NUMERIC(15,2)` to PostgreSQL 17, which rounds 1.005 to 1.01 and rejects 10^13 there. */
    public function testAPrecisionAndAScaleRenderOnADecimal(): void
    {
        $this->assertSame('"p" DECIMAL(15,2) NULL', Column::create('p', DataType::Decimal)->precision(15, 2)->toSql(new PostgresDialect()));
        $this->assertSame(
            'ALTER TABLE "t" ALTER COLUMN "p" TYPE DECIMAL(15,2), ALTER COLUMN "p" DROP NOT NULL, ALTER COLUMN "p" DROP DEFAULT',
            Table::alter('t')->modifyColumn(Column::create('p', DataType::Decimal)->precision(15, 2))->toSql(new PostgresDialect())
        );
    }

    /** What the default dialect refuses of a size, PostgreSQL's refuses too, before its own refusal of a size. */
    public function testASizeIsRefusedHereAsEverywhere(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A scale goes on a DECIMAL column alone, and n is INT.');

        Column::create('n', DataType::Int)->precision(11, 2)->toSql(new PostgresDialect());
    }

    public function testALengthIsRefusedWherePostgresTakesNone(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL takes no length on INT; drop the length of n.');

        Column::create('n', DataType::Int)->length(11)->toSql(new PostgresDialect());
    }

    public function testAutoIncrementBecomesAnIdentityColumn(): void
    {
        $this->assertSame(
            '"id" INT NOT NULL GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY',
            Column::create('id', DataType::Int)->autoIncrement()->primaryKey()->toSql(new PostgresDialect())
        );
        $this->assertSame('"id" BIGINT NOT NULL GENERATED BY DEFAULT AS IDENTITY', Column::create('id', DataType::BigInt)->autoIncrement()->toSql(new Postgres15Dialect()));
    }

    public function testANullableColumnStaysNullableWithoutIdentity(): void
    {
        $this->assertSame('"c" INT NULL', Column::create('c', DataType::Int)->toSql(new PostgresDialect()));
        $this->assertSame('"c" INT NOT NULL', Column::create('c', DataType::Int)->nullable(false)->toSql(new PostgresDialect()));
    }

    /** PostgreSQL 18 rejects `NULL PRIMARY KEY`, which 14 to 17 build as NOT NULL (#161). */
    #[DataProvider('keyProvider')]
    public function testAPrimaryKeyIsNotNullWhateverTheColumnDeclares(PostgresDialect $dialect): void
    {
        $key = Column::create('id', DataType::Uuid)->primaryKey();

        $this->assertSame('CREATE TABLE "t" ("id" UUID NOT NULL PRIMARY KEY)', Table::create('t')->column($key)->toSql($dialect));
        $this->assertSame('ALTER TABLE "t" ADD COLUMN "id" UUID NOT NULL PRIMARY KEY', Table::alter('t')->addColumn($key)->toSql($dialect));
        $this->assertSame(
            '"k" INT NOT NULL GENERATED ALWAYS AS ("a") STORED PRIMARY KEY',
            Column::create('k', DataType::Int)->primaryKey()->generatedAs(Expression::ref('a'), stored: true)->toSql($dialect)
        );
    }

    /** @return array<string, array{PostgresDialect}> */
    public static function keyProvider(): array
    {
        return [
            'PostgresDialect' => [new PostgresDialect()],
            'PostgresDialect, 18' => [new PostgresDialect('18')],
            'Postgres15Dialect, 18' => [new Postgres15Dialect('18')],
        ];
    }

    public function testAnIdentityColumnTakesNoDefault(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL takes no DEFAULT on an identity column; drop autoIncrement() or the default of id.');

        Column::create('id', DataType::Int)->autoIncrement()->default(Expression::val(5))->toSql(new PostgresDialect());
    }

    public function testTheIssuesTableRendersAsPostgresDdl(): void
    {
        $sql = Table::create('t')
            ->column(Column::create('id', DataType::Int)->autoIncrement())
            ->column(Column::create('at', DataType::DateTime))
            ->column(Column::create('r', DataType::Double))
            ->column(Column::create('b', DataType::Blob))
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame(
            'CREATE TABLE "t" ("id" INT NOT NULL GENERATED BY DEFAULT AS IDENTITY, "at" TIMESTAMP NULL, "r" DOUBLE PRECISION NULL, "b" BYTEA NULL)',
            $sql
        );
    }

    /** @param Closure(): Column $column */
    #[DataProvider('modifyProvider')]
    public function testModifyColumnBecomesAlterColumn(Closure $column, string $expected): void
    {
        $this->assertSame('ALTER TABLE "t" ' . $expected, Table::alter('t')->modifyColumn($column())->toSql(new PostgresDialect()));
    }

    /** @return array<string, array{Closure(): Column, string}> */
    public static function modifyProvider(): array
    {
        return [
            'nullable, no default' => [
                static fn (): Column => Column::create('r', DataType::Double),
                'ALTER COLUMN "r" TYPE DOUBLE PRECISION, ALTER COLUMN "r" DROP NOT NULL, ALTER COLUMN "r" DROP DEFAULT',
            ],
            'not null, with a default' => [
                static fn (): Column => Column::create('n', DataType::BigInt)->nullable(false)->default(Expression::val(7)),
                'ALTER COLUMN "n" TYPE BIGINT, ALTER COLUMN "n" SET NOT NULL, ALTER COLUMN "n" SET DEFAULT 7',
            ],
        ];
    }

    /**
     * Given the definition the column had, the change leaves out a type that PostgreSQL writes the same
     * for both: PostgreSQL 14 to 18 take it for a change, and refuse it where a view uses the column
     * (#182). The nullability and the default stay, so the column is what its definition says whatever it
     * was. A definition PostgreSQL has no form of tells nothing, and refuses nothing.
     *
     * @param Closure(): Column $column
     * @param Closure(): Column $from
     */
    #[DataProvider('modifyFromProvider')]
    public function testModifyColumnLeavesOutATypeThatStaysTheSame(Closure $column, Closure $from, string $expected): void
    {
        $this->assertSame('ALTER TABLE "t" ' . $expected, Table::alter('t')->modifyColumn($column(), from: $from())->toSql(new PostgresDialect()));
    }

    /** @return array<string, array{Closure(): Column, Closure(): Column, string}> */
    public static function modifyFromProvider(): array
    {
        $name = static fn (int $length = 20): Column => Column::create('c', DataType::VarChar)->length($length);
        $of = static fn (DataType $type): Column => Column::create('c', $type);
        $rest = 'ALTER COLUMN "c" DROP NOT NULL, ALTER COLUMN "c" DROP DEFAULT';

        return [
            'a default given and NOT NULL dropped' => [
                static fn (): Column => $name()->default('none'),
                static fn (): Column => $name()->nullable(false),
                'ALTER COLUMN "c" DROP NOT NULL, ALTER COLUMN "c" SET DEFAULT \'none\'',
            ],
            'NOT NULL set and a default dropped' => [
                static fn (): Column => $name()->nullable(false),
                static fn (): Column => $name()->default('none'),
                'ALTER COLUMN "c" SET NOT NULL, ALTER COLUMN "c" DROP DEFAULT',
            ],
            'the definition it had' => [static fn (): Column => $name(), static fn (): Column => $name(), $rest],
            'another length' => [static fn (): Column => $name(40), static fn (): Column => $name(), 'ALTER COLUMN "c" TYPE VARCHAR(40), ' . $rest],
            'another type PostgreSQL gives the same name' => [static fn (): Column => $of(DataType::SmallInt), static fn (): Column => $of(DataType::TinyInt), $rest],
            'an expression of a virtual column, which this version has none of, dropped' => [
                static fn (): Column => $of(DataType::Int),
                static fn (): Column => $of(DataType::Int)->generatedAs(Expression::ref('a')),
                $rest,
            ],
            'an identity' => [
                static fn (): Column => $of(DataType::Int)->autoIncrement(),
                static fn (): Column => $of(DataType::Int)->autoIncrement(),
                'ALTER COLUMN "c" SET NOT NULL',
            ],
            'a length PostgreSQL has none of, dropped' => [
                static fn (): Column => $of(DataType::Int),
                static fn (): Column => $of(DataType::Int)->length(11),
                'ALTER COLUMN "c" TYPE INT, ' . $rest,
            ],
            'a scale no engine has on the type, dropped' => [
                static fn (): Column => $of(DataType::Int),
                static fn (): Column => $of(DataType::Int)->precision(5, 2),
                'ALTER COLUMN "c" TYPE INT, ' . $rest,
            ],
        ];
    }

    /**
     * @param Closure(): Column  $column
     * @param Closure(): ?Column $from
     */
    #[DataProvider('unmodifiableProvider')]
    public function testModifyColumnRefusesWhatAlterColumnCannotDo(Closure $column, Closure $from): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL cannot make id an identity or a primary key through ALTER COLUMN.');

        Table::alter('t')->modifyColumn($column(), $from())->toSql(new PostgresDialect());
    }

    /** @return array<string, array{Closure(): Column, Closure(): ?Column}> */
    public static function unmodifiableProvider(): array
    {
        $none = static fn (): ?Column => null;

        return [
            'identity' => [static fn (): Column => Column::create('id', DataType::Int)->autoIncrement(), $none],
            'primary key' => [static fn (): Column => Column::create('id', DataType::Int)->primaryKey(), $none],
            'an identity of a column that was none' => [static fn (): Column => Column::create('id', DataType::Int)->autoIncrement(), static fn (): Column => Column::create('id', DataType::Int)],
            'a primary key of a column that was one' => [static fn (): Column => Column::create('id', DataType::Int)->primaryKey(), static fn (): Column => Column::create('id', DataType::Int)->primaryKey()],
        ];
    }

    /** A column that was an identity and is not ends it, which is an operation of its own on PostgreSQL. */
    public function testModifyColumnRefusesToEndAnIdentity(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL cannot end the identity of id through ALTER COLUMN.');

        Table::alter('t')->modifyColumn(Column::create('id', DataType::BigInt)->nullable(false), Column::create('id', DataType::Int)->autoIncrement())->toSql(new PostgresDialect());
    }

    /**
     * A column that is an identity, and was one by what the change holds of it, stays one: its type
     * changes, it is NOT NULL as an identity is whatever the column declares, and the default, which
     * PostgreSQL refuses to set or drop on an identity, is left out, in a statement of its own and
     * beside a comment too.
     */
    public function testAnIdentityThatWasOneStaysOne(): void
    {
        $identity = static fn (DataType $type): Column => Column::create('id', $type)->autoIncrement()->nullable(false);
        $change = 'ALTER TABLE "t" ALTER COLUMN "id" TYPE BIGINT, ALTER COLUMN "id" SET NOT NULL';
        $declaredNullable = Column::create('id', DataType::BigInt)->autoIncrement();

        $this->assertSame($change, Table::alter('t')->modifyColumn($identity(DataType::BigInt), $identity(DataType::Int))->toSql(new PostgresDialect()));
        $this->assertSame($change, Table::alter('t')->modifyColumn($declaredNullable, $identity(DataType::Int))->toSql(new PostgresDialect()));
        $this->assertSame(
            ['ALTER TABLE "t" RENAME COLUMN "a" TO "b"', $change, 'COMMENT ON COLUMN "t"."id" IS \'Key\''],
            Table::alter('t')->renameColumn('a', 'b')->modifyColumn($identity(DataType::BigInt)->comment('Key'), $identity(DataType::Int))->toStatements(new PostgresDialect())
        );
    }

    /**
     * PostgreSQL 14, 16, 17 and 18 take a stored generated column, as a primary key too, and 18 alone
     * a virtual one; 17 and 18 take `SET EXPRESSION`, beside the changes of the column's type and
     * nullability, and 14 and 16 reject it as a syntax error.
     *
     * @param Closure(): string $render
     */
    #[DataProvider('generatedProvider')]
    public function testAGeneratedColumnRendersWherePostgresHasIt(Closure $render, string $sql): void
    {
        $this->assertSame($sql, $render());
    }

    /** @return array<string, array{Closure(): string, string}> */
    public static function generatedProvider(): array
    {
        $column = static fn (): Column => Column::create('b', DataType::Int)->nullable(false);
        $change = 'ALTER TABLE "t" ALTER COLUMN "b" TYPE INT, ALTER COLUMN "b" SET NOT NULL, ALTER COLUMN "b" SET EXPRESSION AS (("a" + 2))';

        return [
            'stored, without a version' => [
                static fn (): string => $column()->generatedAs(Expression::add('a', 1), stored: true)->toSql(new PostgresDialect()),
                '"b" INT NOT NULL GENERATED ALWAYS AS (("a" + 1)) STORED',
            ],
            'stored, as the primary key' => [
                static fn (): string => $column()->primaryKey()->generatedAs(Expression::ref('a'), stored: true)->toSql(new PostgresDialect('14')),
                '"b" INT NOT NULL GENERATED ALWAYS AS ("a") STORED PRIMARY KEY',
            ],
            'virtual, from 18' => [
                static fn (): string => $column()->generatedAs(Expression::add('a', 1))->toSql(new PostgresDialect('18')),
                '"b" INT NOT NULL GENERATED ALWAYS AS (("a" + 1)) VIRTUAL',
            ],
            'virtual, added from 18' => [
                static fn (): string => Table::alter('t')->addColumn(Column::create('b', DataType::Int)->generatedAs(Expression::add('a', 1)))->toSql(new PostgresDialect('18')),
                'ALTER TABLE "t" ADD COLUMN "b" INT NULL GENERATED ALWAYS AS (("a" + 1)) VIRTUAL',
            ],
            'a stored one changed, from 17' => [
                static fn (): string => Table::alter('t')->modifyColumn($column()->generatedAs(Expression::add('a', 2), stored: true))->toSql(new PostgresDialect('17')),
                $change,
            ],
            'a virtual one changed, from 18' => [
                static fn (): string => Table::alter('t')->modifyColumn($column()->generatedAs(Expression::add('a', 2)))->toSql(new PostgresDialect('18')),
                $change,
            ],
        ];
    }

    /**
     * A generated column leaves out an expression that stays the same as it does a type: for the same one
     * of a stored column, PostgreSQL 17 and 18 write the whole table again. What is left runs from 14,
     * where PostgreSQL has no `SET EXPRESSION`.
     *
     * @param Closure(): Column $column
     * @param Closure(): Column $from
     */
    #[DataProvider('generatedFromProvider')]
    public function testAGeneratedColumnLeavesOutAnExpressionThatStaysTheSame(string $version, Closure $column, Closure $from, string $expected): void
    {
        $this->assertSame('ALTER TABLE "t" ' . $expected, Table::alter('t')->modifyColumn($column(), from: $from())->toSql(new PostgresDialect($version)));
    }

    /** @return array<string, array{string, Closure(): Column, Closure(): Column, string}> */
    public static function generatedFromProvider(): array
    {
        $plus = static fn (int $n, bool $stored = true, DataType $type = DataType::Int): Column => Column::create('b', $type)->generatedAs(Expression::add('a', $n), stored: $stored);
        $expression = 'ALTER COLUMN "b" DROP NOT NULL, ALTER COLUMN "b" SET EXPRESSION AS (("a" + 1))';

        return [
            'another type' => [
                '14',
                static fn (): Column => $plus(1, type: DataType::BigInt),
                static fn (): Column => $plus(1),
                'ALTER COLUMN "b" TYPE BIGINT, ALTER COLUMN "b" DROP NOT NULL',
            ],
            'NOT NULL' => ['16', static fn (): Column => $plus(1)->nullable(false), static fn (): Column => $plus(1), 'ALTER COLUMN "b" SET NOT NULL'],
            'NOT NULL on a virtual one' => ['18', static fn (): Column => $plus(1, stored: false)->nullable(false), static fn (): Column => $plus(1, stored: false), 'ALTER COLUMN "b" SET NOT NULL'],
            'another expression' => ['17', static fn (): Column => $plus(1), static fn (): Column => $plus(2), $expression],
            'the expression of one said to have been virtual, where there was none' => ['17', static fn (): Column => $plus(1), static fn (): Column => $plus(1, stored: false), $expression],
        ];
    }

    /**
     * No ALTER COLUMN changes a column between written, stored and virtual (#185). PostgreSQL 18 and 19
     * run `SET EXPRESSION` on a virtual column said to be stored, or the other way, and leave it as it
     * was; every version rejects one on a written column, and a default on a generated one.
     *
     * @param Closure(): Column $column
     * @param Closure(): Column $from
     */
    #[DataProvider('kindProvider')]
    public function testAColumnStaysWrittenStoredOrVirtual(string $version, Closure $column, Closure $from, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        Table::alter('t')->modifyColumn($column()->comment('b'), from: $from())->toStatements(new PostgresDialect($version));
    }

    /** @return array<string, array{string, Closure(): Column, Closure(): Column, string}> */
    public static function kindProvider(): array
    {
        $written = static fn (): Column => Column::create('b', DataType::Int);
        $stored = static fn (): Column => $written()->generatedAs(Expression::ref('a'), stored: true);
        $virtual = static fn (): Column => $written()->generatedAs(Expression::ref('a'));
        $again = '; drop the column and add it again.';

        return [
            'virtual to stored' => ['18', $stored, $virtual, "PostgreSQL cannot make b stored through ALTER COLUMN, as it was virtual{$again}"],
            'stored to virtual' => ['18', $virtual, $stored, "PostgreSQL cannot make b virtual through ALTER COLUMN, as it was stored{$again}"],
            'written to stored' => ['14', $stored, $written, "PostgreSQL cannot make b stored through ALTER COLUMN, as it was written{$again}"],
            'written to virtual' => ['18', $virtual, $written, "PostgreSQL cannot make b virtual through ALTER COLUMN, as it was written{$again}"],
            'stored to written' => ['14', $written, $stored, 'PostgreSQL cannot make b written through ALTER COLUMN, as it was stored.'],
            'virtual to written' => ['18', $written, $virtual, 'PostgreSQL cannot make b written through ALTER COLUMN, as it was virtual.'],
            'stored to virtual, before 18' => ['17', $virtual, $stored, 'PostgreSQL supports a virtual generated column from 18, and this dialect renders for 17.'],
        ];
    }

    /**
     * PostgreSQL 17 rejects `VIRTUAL` as a syntax error, as 14 and 16 reject `SET EXPRESSION`, and 18
     * rejects a primary key on a virtual column: "primary keys on virtual generated columns are not
     * supported". A virtual column is refused before 18 whatever changes of it.
     *
     * @param Closure(): string $render
     */
    #[DataProvider('ungeneratedProvider')]
    public function testAGeneratedColumnIsRefusedWherePostgresHasNone(Closure $render, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        $render();
    }

    /** @return array<string, array{Closure(): string, string}> */
    public static function ungeneratedProvider(): array
    {
        $virtual = static fn (): Column => Column::create('b', DataType::Int)->generatedAs(Expression::add('a', 1));
        $stored = static fn (): Column => Column::create('b', DataType::Int)->generatedAs(Expression::add('a', 1), stored: true);
        $since18 = 'PostgreSQL supports a virtual generated column from 18, and this dialect ';
        $since17 = "PostgreSQL supports a change to a generated column's expression from 17, and this dialect ";

        return [
            'virtual, before 18' => [static fn (): string => $virtual()->toSql(new PostgresDialect('17')), $since18 . 'renders for 17.'],
            'virtual, without a version' => [static fn (): string => $virtual()->toSql(new PostgresDialect()), $since18 . 'has no version'],
            'virtual, added before 18' => [static fn (): string => Table::alter('t')->addColumn($virtual())->toSql(new Postgres15Dialect()), $since18 . 'renders for 15.'],
            'virtual, as the primary key' => [
                static fn (): string => $virtual()->primaryKey()->toSql(new PostgresDialect('18')),
                'PostgreSQL has no primary key on a virtual generated column; generate b with stored: true.',
            ],
            'changed, before 17' => [static fn (): string => Table::alter('t')->modifyColumn($stored())->toSql(new PostgresDialect('16')), $since17 . 'renders for 16.'],
            'changed, without a version' => [static fn (): string => Table::alter('t')->modifyColumn($stored())->toSql(new PostgresDialect()), $since17 . 'has no version'],
            'a virtual one changed, before 18' => [static fn (): string => Table::alter('t')->modifyColumn($virtual())->toSql(new PostgresDialect('17')), $since18 . 'renders for 17.'],
            'given another expression, before 17' => [
                static fn (): string => Table::alter('t')->modifyColumn($stored(), from: Column::create('b', DataType::Int)->generatedAs(Expression::add('a', 2), stored: true))->toSql(new PostgresDialect('16')),
                $since17 . 'renders for 16.',
            ],
            'a virtual one given the same expression, before 18' => [
                static fn (): string => Table::alter('t')->modifyColumn($virtual()->nullable(false), from: $virtual())->toSql(new PostgresDialect('17')),
                $since18 . 'renders for 17.',
            ],
        ];
    }

    /** @param Closure(): ?Column $from */
    #[DataProvider('generatedDefaultProvider')]
    public function testAGeneratedColumnChangedTakesNoDefault(Closure $from): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A generated column takes no default; drop the default of b or its generatedAs().');

        Table::alter('t')->modifyColumn(Column::create('b', DataType::Int)->generatedAs(Expression::ref('a'), stored: true)->default(0), $from())->toSql(new PostgresDialect('18'));
    }

    /** @return array<string, array{Closure(): ?Column}> */
    public static function generatedDefaultProvider(): array
    {
        return [
            'of a column not given' => [static fn (): ?Column => null],
            'of the same expression' => [static fn (): Column => Column::create('b', DataType::Int)->generatedAs(Expression::ref('a'), stored: true)],
        ];
    }

    public function testTheOtherAlterOperationsRenderAsBefore(): void
    {
        $this->assertSame(
            'ALTER TABLE "t" ADD COLUMN "z" INT NOT NULL GENERATED BY DEFAULT AS IDENTITY, DROP COLUMN "y"',
            Table::alter('t')->addColumn(Column::create('z', DataType::Int)->autoIncrement())->dropColumn('y')->toSql(new PostgresDialect())
        );
    }

    public function testNoCacheIsACacheOfOneValue(): void
    {
        $this->assertSame('CREATE SEQUENCE "s" CACHE 1 NO CYCLE', Sequence::create('s')->noCache()->noCycle()->toSql(new PostgresDialect()));
        $this->assertSame('ALTER SEQUENCE "s" CACHE 1', Sequence::alter('s')->noCache()->toSql(new Postgres15Dialect()));
        $this->assertSame('CREATE SEQUENCE "s" CACHE 10', Sequence::create('s')->cache(10)->toSql(new PostgresDialect()));
    }

    public function testARenameAloneRenders(): void
    {
        $this->assertSame('ALTER TABLE "t" RENAME COLUMN "a" TO "b"', Table::alter('t')->renameColumn('a', 'b')->toSql(new PostgresDialect()));
        $this->assertSame('ALTER TABLE "t" RENAME TO "u"', Table::alter('t')->renameTo('u')->toSql(new Postgres15Dialect()));
        $this->assertSame('ALTER TABLE "rep"."t" RENAME TO "u"', Table::alter('rep.t')->renameTo('u')->toSql(new PostgresDialect()));
        $this->assertSame('ALTER TABLE "rep"."t" RENAME TO "t.1"', Table::alter('rep.t')->renameTo('t\.1')->toSql(new PostgresDialect()));
    }

    /**
     * A schema in the new name is a syntax error to PostgreSQL 14 to 18, the table's own as any other (#145).
     *
     * @param Closure(): mixed $render
     */
    #[DataProvider('qualifiedRenameProvider')]
    public function testASchemaInATablesNewNameIsRefused(Closure $render, string $name): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage("PostgreSQL renames a table inside its own schema, and moves it to another with SET SCHEMA; name {$name} without the schema, or write \\. for a dot that is part of the name.");

        $render();
    }

    /** @return array<string, array{Closure(): mixed, string}> */
    public static function qualifiedRenameProvider(): array
    {
        return [
            'another schema' => [static fn (): string => Table::alter('rep.t')->renameTo('arch.u')->toSql(new PostgresDialect()), 'arch.u'],
            "the table's own schema" => [static fn (): string => Table::alter('rep.t')->renameTo('rep.u')->toSql(new PostgresDialect('18')), 'rep.u'],
            'a table in no schema' => [static fn (): string => Table::alter('t')->renameTo('arch.u')->toSql(new Postgres15Dialect()), 'arch.u'],
            'a dot of the name beside it' => [static fn (): string => Table::alter('rep.t')->renameTo('arch.t\.1')->toSql(new PostgresDialect()), 'arch.t\.1'],
            'a statement of its own' => [static fn (): array => Table::alter('rep.t')->dropColumn('a')->renameTo('arch.u')->toStatements(new PostgresDialect()), 'arch.u'],
        ];
    }

    /** @param Closure(): Table $table */
    #[DataProvider('accompaniedRenameProvider')]
    public function testARenameBesideAnotherOperationIsRefused(Closure $table): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL takes a rename only as the one operation of its ALTER TABLE; toStatements() gives it one of its own.');

        $table()->toSql(new PostgresDialect());
    }

    /** @return array<string, array{Closure(): Table}> */
    public static function accompaniedRenameProvider(): array
    {
        return [
            'a column, after another operation' => [static fn (): Table => Table::alter('t')->dropColumn('c')->renameColumn('a', 'b')],
            'a column, before another operation' => [static fn (): Table => Table::alter('t')->renameColumn('a', 'b')->dropColumn('c')],
            'the table, after another operation' => [static fn (): Table => Table::alter('t')->dropColumn('c')->renameTo('u')],
            'two columns' => [static fn (): Table => Table::alter('t')->renameColumn('a', 'b')->renameColumn('c', 'd')],
            'a column and the table' => [static fn (): Table => Table::alter('t')->renameColumn('a', 'b')->renameTo('u')],
        ];
    }

    /**
     * PostgreSQL keeps an index in its table's schema. CREATE takes the schema on the table, as the
     * index's name cannot carry one, and DROP, which names no table, takes it on the index (#122).
     *
     * @param Closure(): Dialect $dialect
     */
    #[DataProvider('postgresProvider')]
    public function testAnIndexTakesTheSchemaOfItsTable(Closure $dialect): void
    {
        $dialect = $dialect();

        $this->assertSame('CREATE INDEX "ix" ON "t" ("a")', Index::create('ix')->table('t')->columns(['a'])->toSql($dialect));
        $this->assertSame('CREATE UNIQUE INDEX "ix" ON "rep"."t" ("a")', Index::create('ix')->table('rep.t')->columns(['a'])->unique()->toSql($dialect));
        $this->assertSame('DROP INDEX "ix"', Index::drop('ix')->toSql($dialect));
        $this->assertSame('DROP INDEX "ix"', Index::drop('ix')->table('t')->toSql($dialect));
        $this->assertSame('DROP INDEX IF EXISTS "rep"."ix" CASCADE', Index::drop('ix')->table('rep.t')->ifExists()->cascade()->toSql($dialect));
        $this->assertSame('DROP INDEX "app"."rep"."ix"', Index::drop('ix')->table('app.rep.t')->toSql($dialect));
        $this->assertSame('DROP INDEX "ix"', Index::drop('ix')->table('t\.1')->toSql($dialect));
        $this->assertSame('DROP INDEX "re.p"."ix"', Index::drop('ix')->table('re\.p.t\.1')->toSql($dialect));
    }

    /**
     * Both PostgreSQL dialects.
     *
     * @return array<string, array{Closure(): Dialect}>
     */
    public static function postgresProvider(): array
    {
        return [
            'PostgresDialect' => [static fn (): Dialect => new PostgresDialect()],
            'Postgres15Dialect' => [static fn (): Dialect => new Postgres15Dialect()],
        ];
    }

    /**
     * An index's name is one identifier, a dot in it included, and its schema comes from its table
     * alone (#128). Split at the dot, the name indexed another table, or was refused.
     *
     * @param Closure(): Dialect $dialect
     */
    #[DataProvider('postgresProvider')]
    public function testAnIndexNameIsOneIdentifier(Closure $dialect): void
    {
        $dialect = $dialect();

        $this->assertSame('CREATE INDEX "rep.ix" ON "t" ("a")', Index::create('rep.ix')->table('t')->columns(['a'])->toSql($dialect));
        $this->assertSame('CREATE INDEX "main.ix" ON "rep"."t" ("a")', Index::create('main.ix')->table('rep.t')->columns(['a'])->toSql($dialect));
        $this->assertSame('DROP INDEX "rep.ix"', Index::drop('rep.ix')->toSql($dialect));
        $this->assertSame('DROP INDEX "rep"."main.ix"', Index::drop('main.ix')->table('rep.t')->toSql($dialect));
        $this->assertSame('DROP INDEX "a""b.c"', Index::drop('a"b.c')->toSql($dialect));
    }

    /** PostgreSQL takes every part of an index, each where the base renders it (#86). */
    public function testEveryPartOfAnIndexRenders(): void
    {
        $this->assertSame(
            'CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS "ix" ON "rep"."t" USING BTREE ((LOWER("email")) DESC NULLS LAST) INCLUDE ("name") WHERE ("deleted_at" IS NULL)',
            Index::create('ix')->table('rep.t')
                ->columns([new Order(Expression::func('LOWER', 'email'), Direction::DESC)->nullsLast()])
                ->unique()->ifNotExists()->concurrently()
                ->using(IndexMethod::BTree)->include(['name'])->where(Expression::isNull('deleted_at'))
                ->toSql(new PostgresDialect())
        );
        $this->assertSame('CREATE INDEX "ix" ON "t" USING GIN ("tags")', Index::create('ix')->table('t')->columns(['tags'])->using(IndexMethod::Gin)->toSql(new PostgresDialect()));
    }

    /**
     * An index drops concurrently in its table's schema, and with `CASCADE` only when it drops
     * otherwise, which is all PostgreSQL takes.
     */
    public function testAnIndexDropsConcurrentlyOnlyWithoutCascade(): void
    {
        $dialect = new PostgresDialect();

        $this->assertSame('DROP INDEX CONCURRENTLY IF EXISTS "rep"."ix"', Index::drop('ix')->table('rep.t')->ifExists()->concurrently()->toSql($dialect));
        $this->assertSame('DROP INDEX "ix" CASCADE', Index::drop('ix')->cascade()->toSql($dialect));

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL drops an index concurrently only without CASCADE.');

        Index::drop('ix')->cascade()->concurrently()->toSql($dialect);
    }

    /**
     * An index split from a new table is built as inside it, without `CONCURRENTLY`, which PostgreSQL
     * refuses in the transaction the statements may run in; one split from ALTER TABLE keeps it, as the
     * table is in use. The table's index keeps its own.
     */
    public function testAnIndexOfANewTableIsBuiltWithoutConcurrently(): void
    {
        $index = Index::create('i')->columns(['a'])->concurrently();

        $this->assertSame(
            ['CREATE TABLE "t" ("a" INT NULL)', 'CREATE INDEX "i" ON "t" ("a")'],
            Table::create('t')->column(Column::create('a', DataType::Int))->index($index)->toStatements(new PostgresDialect())
        );
        $this->assertSame(['CREATE INDEX CONCURRENTLY "i" ON "t" ("a")'], Table::alter('t')->index($index)->toStatements(new PostgresDialect()));
        $this->assertTrue($index->concurrently);
    }

    /** PostgreSQL has no index inside its table, so its dialects refuse one asked for directly. */
    public function testAnIndexDefinitionIsRefused(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL has no index inside CREATE or ALTER TABLE; toStatements() gives i a CREATE INDEX of its own.');

        new PostgresDialect()->renderIndexDefinition(Index::create('i')->columns(['a']), Table::create('t'));
    }

    public function testRenderingLeavesTheIndexAsItWas(): void
    {
        $created = Index::create('rep.ix')->table('t')->columns(['a']);
        $dropped = Index::drop('ix')->table('rep.t');
        $created->toSql(new PostgresDialect());
        $dropped->toSql(new PostgresDialect());

        $this->assertSame('CREATE INDEX `rep.ix` ON `t` (`a`)', (string) $created);
        $this->assertSame('DROP INDEX `ix`', (string) $dropped);
    }

    /**
     * A table is followed by a CREATE INDEX for each of its indexes, which PostgreSQL 17 takes in no
     * CREATE TABLE, on the table's schema.
     *
     * @param Closure(): Dialect $dialect
     */
    #[DataProvider('postgresProvider')]
    public function testEachIndexOfATableIsAStatementAfterIt(Closure $dialect): void
    {
        $table = Table::create('rep.orders')
            ->column(Column::create('user_id', DataType::Int))
            ->column(Column::create('ref', DataType::VarChar)->length(8))
            ->index(Index::create('idx_user')->columns(['user_id']))
            ->index(Index::create('uq_ref')->table('rep.orders')->columns(['ref'])->unique())
        ;

        $this->assertSame([
            'CREATE TABLE "rep"."orders" ("user_id" INT NULL, "ref" VARCHAR(8) NULL)',
            'CREATE INDEX "idx_user" ON "rep"."orders" ("user_id")',
            'CREATE UNIQUE INDEX "uq_ref" ON "rep"."orders" ("ref")',
        ], $table->toStatements($dialect()));
    }

    /**
     * The table's guard goes on each of its indexes, so the statements run again create nothing
     * twice, and an index's own guard goes on it alone.
     */
    public function testAnIndexCarriesTheGuardOfItsTable(): void
    {
        $table = static fn (): Table => Table::create('t')
            ->column(Column::create('a', DataType::Int))
            ->index(Index::create('i')->columns(['a'])->ifNotExists())
            ->index(Index::create('j')->columns(['a']))
        ;

        $this->assertSame(
            ['CREATE TABLE IF NOT EXISTS "t" ("a" INT NULL)', 'CREATE INDEX IF NOT EXISTS "i" ON "t" ("a")', 'CREATE INDEX IF NOT EXISTS "j" ON "t" ("a")'],
            $table()->ifNotExists()->toStatements(new PostgresDialect())
        );
        $this->assertSame(
            ['CREATE TABLE "t" ("a" INT NULL)', 'CREATE INDEX IF NOT EXISTS "i" ON "t" ("a")', 'CREATE INDEX "j" ON "t" ("a")'],
            $table()->toStatements(new PostgresDialect())
        );
    }

    /**
     * An ALTER TABLE splits where PostgreSQL 17 takes an index or a rename only in a statement of its
     * own, and its operations keep their order. After the table's rename, a statement names it as
     * renamed.
     */
    public function testAnAlterTableSplitsWherePostgresTakesAnOperationAlone(): void
    {
        $table = Table::alter('t')
            ->addColumn(Column::create('b', DataType::Int))
            ->modifyColumn(Column::create('a', DataType::BigInt)->nullable(false))
            ->renameColumn('b', 'd')
            ->index(Index::create('ix_d')->columns(['d']))
            ->dropColumn('c')
            ->renameTo('u')
            ->constraint(UniqueKey::create('uq_d')->columns(['d']))
            ->dropConstraint('ck')
            ->index(Index::create('ix_a')->columns(['a'])->ifNotExists())
            ->addColumn(Column::create('e', DataType::Int))
        ;

        $this->assertSame([
            'ALTER TABLE "t" ADD COLUMN "b" INT NULL, ALTER COLUMN "a" TYPE BIGINT, ALTER COLUMN "a" SET NOT NULL, ALTER COLUMN "a" DROP DEFAULT',
            'ALTER TABLE "t" RENAME COLUMN "b" TO "d"',
            'CREATE INDEX "ix_d" ON "t" ("d")',
            'ALTER TABLE "t" DROP COLUMN "c"',
            'ALTER TABLE "t" RENAME TO "u"',
            'ALTER TABLE "u" ADD CONSTRAINT "uq_d" UNIQUE ("d"), DROP CONSTRAINT "ck"',
            'CREATE INDEX IF NOT EXISTS "ix_a" ON "u" ("a")',
            'ALTER TABLE "u" ADD COLUMN "e" INT NULL',
        ], $table->toStatements(new PostgresDialect()));
    }

    /**
     * A change of a column's type and one of a generated column's expression, of one column or of two, are
     * an ALTER TABLE each, which PostgreSQL 17 to 19 can fail to run as one (#186). The first holds what
     * PostgreSQL runs before an expression, and the second each expression, with its column's nullability,
     * and the constraints added. In one statement, the operations are written as they were queued.
     *
     * @param Closure(): Table $table
     * @param list<string>     $statements
     */
    #[DataProvider('typeAndExpressionProvider')]
    public function testATypeAndAnExpressionChangeInAnAlterTableEach(Closure $table, array $statements): void
    {
        $this->assertSame($statements, $table()->toStatements(new PostgresDialect('17')));
    }

    /** @return array<string, array{Closure(): Table, list<string>}> */
    public static function typeAndExpressionProvider(): array
    {
        $of = static fn (string $name, DataType $type, int $times): Column => Column::create($name, $type)->generatedAs(Expression::mul('a', $times), stored: true);
        $plain = static fn (DataType $type): Column => Column::create('p', $type);

        return [
            'of one column' => [
                static fn (): Table => Table::alter('t')->modifyColumn($of('g', DataType::BigInt, 3), from: $of('g', DataType::Int, 2)),
                ['ALTER TABLE "t" ALTER COLUMN "g" TYPE BIGINT', 'ALTER TABLE "t" ALTER COLUMN "g" DROP NOT NULL, ALTER COLUMN "g" SET EXPRESSION AS (("a" * 3))'],
            ],
            'of one column, which the change does not say was the same' => [
                static fn (): Table => Table::alter('t')->modifyColumn($of('g', DataType::Int, 3)->nullable(false)),
                ['ALTER TABLE "t" ALTER COLUMN "g" TYPE INT', 'ALTER TABLE "t" ALTER COLUMN "g" SET NOT NULL, ALTER COLUMN "g" SET EXPRESSION AS (("a" * 3))'],
            ],
            'of two columns, the expression first' => [
                static fn (): Table => Table::alter('t')->modifyColumn($of('g', DataType::Int, 3), from: $of('g', DataType::Int, 2))->modifyColumn($plain(DataType::BigInt)->default(1), from: $plain(DataType::Int)),
                ['ALTER TABLE "t" ALTER COLUMN "p" TYPE BIGINT, ALTER COLUMN "p" DROP NOT NULL, ALTER COLUMN "p" SET DEFAULT 1', 'ALTER TABLE "t" ALTER COLUMN "g" DROP NOT NULL, ALTER COLUMN "g" SET EXPRESSION AS (("a" * 3))'],
            ],
            'beside every other operation, and two comments' => [
                static fn (): Table => Table::alter('t')
                    ->constraint(Check::create('ck')->condition(Expression::gt('g', 2)))
                    ->modifyColumn($of('g', DataType::BigInt, 3)->comment('g'), from: $of('g', DataType::Int, 2))
                    ->addColumn(Column::create('n', DataType::Int)->comment('n'))
                    ->modifyColumn($of('h', DataType::BigInt, 2), from: $of('h', DataType::Int, 2))
                    ->dropConstraint('old')
                    ->modifyColumn($plain(DataType::Int), from: $plain(DataType::Int)->default(1))
                    ->constraint(UniqueKey::create('uq')->columns(['g']))
                    ->dropColumn('x'),
                [
                    'ALTER TABLE "t" ALTER COLUMN "g" TYPE BIGINT, ADD COLUMN "n" INT NULL, ALTER COLUMN "h" TYPE BIGINT, ALTER COLUMN "h" DROP NOT NULL, '
                    . 'DROP CONSTRAINT "old", ALTER COLUMN "p" DROP NOT NULL, ALTER COLUMN "p" DROP DEFAULT, DROP COLUMN "x"',
                    'ALTER TABLE "t" ADD CONSTRAINT "ck" CHECK (("g" > 2)), ALTER COLUMN "g" DROP NOT NULL, ALTER COLUMN "g" SET EXPRESSION AS (("a" * 3)), ADD CONSTRAINT "uq" UNIQUE ("g")',
                    'COMMENT ON COLUMN "t"."g" IS \'g\'',
                    'COMMENT ON COLUMN "t"."n" IS \'n\'',
                ],
            ],
            'already in two, around an index' => [
                static fn (): Table => Table::alter('t')->modifyColumn($plain(DataType::BigInt), from: $plain(DataType::Int))
                    ->index(Index::create('ix')->columns(['p']))
                    ->modifyColumn($of('g', DataType::Int, 3), from: $of('g', DataType::Int, 2)),
                [
                    'ALTER TABLE "t" ALTER COLUMN "p" TYPE BIGINT, ALTER COLUMN "p" DROP NOT NULL, ALTER COLUMN "p" DROP DEFAULT',
                    'CREATE INDEX "ix" ON "t" ("p")',
                    'ALTER TABLE "t" ALTER COLUMN "g" DROP NOT NULL, ALTER COLUMN "g" SET EXPRESSION AS (("a" * 3))',
                ],
            ],
            'a type alone, before a constraint' => [
                static fn (): Table => Table::alter('t')->modifyColumn($of('g', DataType::BigInt, 2), from: $of('g', DataType::Int, 2))->constraint(UniqueKey::create('uq')->columns(['g']))->dropColumn('x'),
                ['ALTER TABLE "t" ALTER COLUMN "g" TYPE BIGINT, ALTER COLUMN "g" DROP NOT NULL, ADD CONSTRAINT "uq" UNIQUE ("g"), DROP COLUMN "x"'],
            ],
            'an expression alone, before a drop' => [
                static fn (): Table => Table::alter('t')->modifyColumn($of('g', DataType::Int, 3), from: $of('g', DataType::Int, 2))->dropColumn('x'),
                ['ALTER TABLE "t" ALTER COLUMN "g" DROP NOT NULL, ALTER COLUMN "g" SET EXPRESSION AS (("a" * 3)), DROP COLUMN "x"'],
            ],
        ];
    }

    /** toSql() renders a change of type and of an expression as the one statement it is asked for (#186). */
    public function testATypeAndAnExpressionStayInOneStatementOfToSql(): void
    {
        $of = static fn (DataType $type, int $times): Column => Column::create('g', $type)->generatedAs(Expression::mul('a', $times), stored: true);

        $this->assertSame(
            'ALTER TABLE "t" ALTER COLUMN "g" TYPE BIGINT, ALTER COLUMN "g" DROP NOT NULL, ALTER COLUMN "g" SET EXPRESSION AS (("a" * 3))',
            Table::alter('t')->modifyColumn($of(DataType::BigInt, 3), from: $of(DataType::Int, 2))->toSql(new PostgresDialect('17'))
        );
    }

    /**
     * The validations beside each other are an ALTER TABLE of their own, apart from every other
     * operation, whose lock would hold back every write while PostgreSQL 14 to 18 read the table for
     * them (#171). The operations keep their order, and a validation after the table's rename names it
     * as renamed.
     */
    public function testAnAlterTableSplitsAroundItsValidations(): void
    {
        $table = Table::alter('rep.t')
            ->validateConstraint('fk')
            ->constraint(Check::create('ck')->condition('a > 0')->notValid())
            ->constraint(ForeignKey::create('fk_b')->columns(['b'])->references('r', ['id'])->notValid())
            ->validateConstraint('ck')
            ->validateConstraint('fk_b')
            ->dropColumn('c')
            ->renameTo('u')
            ->validateConstraint('ck_2')
        ;

        $this->assertSame([
            'ALTER TABLE "rep"."t" VALIDATE CONSTRAINT "fk"',
            'ALTER TABLE "rep"."t" ADD CONSTRAINT "ck" CHECK (a > 0) NOT VALID, ADD CONSTRAINT "fk_b" FOREIGN KEY ("b") REFERENCES "r" ("id") NOT VALID',
            'ALTER TABLE "rep"."t" VALIDATE CONSTRAINT "ck", VALIDATE CONSTRAINT "fk_b"',
            'ALTER TABLE "rep"."t" DROP COLUMN "c"',
            'ALTER TABLE "rep"."t" RENAME TO "u"',
            'ALTER TABLE "rep"."u" VALIDATE CONSTRAINT "ck_2"',
        ], $table->toStatements(new PostgresDialect()));
    }

    /** One statement renders where it validates alone, or does nothing of the kind. */
    public function testAValidationRendersBesideNoOtherOperation(): void
    {
        $key = ForeignKey::create('fk')->columns(['a'])->references('r', ['id'])->notValid();

        $this->assertSame('ALTER TABLE "t" VALIDATE CONSTRAINT "fk", VALIDATE CONSTRAINT "ck"', Table::alter('t')->validateConstraint('fk')->validateConstraint('ck')->toSql(new PostgresDialect()));
        $this->assertSame(
            'ALTER TABLE "t" ADD CONSTRAINT "fk" FOREIGN KEY ("a") REFERENCES "r" ("id") NOT VALID, DROP COLUMN "c"',
            Table::alter('t')->constraint($key)->dropColumn('c')->toSql(new PostgresDialect())
        );
    }

    /** @param Closure(): Table $table */
    #[DataProvider('accompaniedValidationProvider')]
    public function testAValidationBesideAnotherOperationIsRefused(Closure $table): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL validates a constraint without blocking writes only in an ALTER TABLE that does nothing else; toStatements() gives it one of its own.');

        $table()->toSql(new PostgresDialect());
    }

    /** @return array<string, array{Closure(): Table}> */
    public static function accompaniedValidationProvider(): array
    {
        $check = static fn (): Check => Check::create('ck')->condition('a > 0')->notValid();

        return [
            'after another operation' => [static fn (): Table => Table::alter('t')->constraint($check())->validateConstraint('ck')],
            'before another operation' => [static fn (): Table => Table::alter('t')->validateConstraint('ck')->dropColumn('c')],
            'between two' => [static fn (): Table => Table::alter('t')->dropColumn('c')->validateConstraint('ck')->dropColumn('d')],
        ];
    }

    /** A table renamed stays in its schema, so the statements after the rename name it there. */
    public function testAStatementAfterARenameNamesTheTableInItsSchema(): void
    {
        $this->assertSame(
            ['ALTER TABLE "rep"."t" RENAME TO "u"', 'ALTER TABLE "rep"."u" ADD COLUMN "b" INT NULL', 'CREATE INDEX "ix_b" ON "rep"."u" ("b")'],
            Table::alter('rep.t')->renameTo('u')->addColumn(Column::create('b', DataType::Int))->index(Index::create('ix_b')->columns(['b']))->toStatements(new PostgresDialect())
        );
    }

    /**
     * A comment is a `COMMENT ON` of its own after the table it describes, and before the table's
     * indexes: the table's, then each column's that has one. PostgreSQL 14 and 18 run each, in a
     * schema and in a transaction, and an empty comment removes the one there is.
     */
    public function testACommentIsAStatementAfterTheTableItDescribes(): void
    {
        $this->assertSame([
            'CREATE TABLE IF NOT EXISTS "rep"."t" ("id" INT NOT NULL, "b" INT NULL, "c" INT NULL)',
            'COMMENT ON TABLE "rep"."t" IS \'People\'',
            'COMMENT ON COLUMN "rep"."t"."id" IS \'The row\'\'s \ key\'',
            'COMMENT ON COLUMN "rep"."t"."c" IS \'\'',
            'CREATE INDEX IF NOT EXISTS "ix_b" ON "rep"."t" ("b")',
        ], Table::create('rep.t')
            ->column(Column::create('id', DataType::Int)->nullable(false)->comment("The row's \\ key"))
            ->column(Column::create('b', DataType::Int))
            ->column(Column::create('c', DataType::Int)->comment(''))
            ->index(Index::create('ix_b')->columns(['b']))
            ->comment('People')
            ->ifNotExists()
            ->toStatements(new PostgresDialect()));
    }

    /**
     * A comment follows the ALTER TABLE that holds the operation it came with, which goes on taking the
     * operations after it; a rename, standing alone, ends it, and the comments after it name the table
     * as renamed.
     */
    public function testAnAlterTableGivesEachCommentAStatementAfterIt(): void
    {
        $table = Table::alter('t')
            ->addColumn(Column::create('b', DataType::Int)->comment('b'))
            ->comment('t')
            ->modifyColumn(Column::create('a', DataType::BigInt)->comment('a'))
            ->addColumn(Column::create('c', DataType::Int))
            ->renameColumn('b', 'd')
            ->renameTo('u')
            ->comment('')
            ->addColumn(Column::create('e', DataType::Int)->comment('e'))
        ;

        $this->assertSame([
            'ALTER TABLE "t" ADD COLUMN "b" INT NULL, ALTER COLUMN "a" TYPE BIGINT, ALTER COLUMN "a" DROP NOT NULL, ALTER COLUMN "a" DROP DEFAULT, ADD COLUMN "c" INT NULL',
            'COMMENT ON COLUMN "t"."b" IS \'b\'',
            'COMMENT ON TABLE "t" IS \'t\'',
            'COMMENT ON COLUMN "t"."a" IS \'a\'',
            'ALTER TABLE "t" RENAME COLUMN "b" TO "d"',
            'ALTER TABLE "t" RENAME TO "u"',
            'COMMENT ON TABLE "u" IS \'\'',
            'ALTER TABLE "u" ADD COLUMN "e" INT NULL',
            'COMMENT ON COLUMN "u"."e" IS \'e\'',
        ], $table->toStatements(new PostgresDialect()));
    }

    public function testAChangeToTheCommentAloneIsItsStatement(): void
    {
        $this->assertSame(['COMMENT ON TABLE "t" IS \'x\''], Table::alter('t')->comment('x')->toStatements(new PostgresDialect()));
        $this->assertSame(
            ['ALTER TABLE "rep"."t" RENAME TO "u"', 'COMMENT ON TABLE "rep"."u" IS \'x\''],
            Table::alter('rep.t')->renameTo('u')->comment('x')->toStatements(new PostgresDialect())
        );
    }

    /**
     * A column that changes, by the definition it had, in its comment alone gets the comment's statement
     * and no ALTER TABLE: PostgreSQL lets the table be read and written under the first, and neither under
     * the second (#182). So does one ALTER COLUMN has no form for, as nothing asks for one.
     *
     * @param Closure(): Column $column
     */
    #[DataProvider('commentAloneProvider')]
    public function testAColumnThatChangesInItsCommentAloneGetsNoAlterTable(Closure $column, ?string $was, string $is): void
    {
        $this->assertSame(
            ["COMMENT ON COLUMN \"rep\".\"t\".\"c\" IS '{$is}'"],
            Table::alter('rep.t')->modifyColumn($column()->comment($is), from: $column()->comment($was))->toStatements(new PostgresDialect('16'))
        );
    }

    /** @return array<string, array{Closure(): Column, ?string, string}> */
    public static function commentAloneProvider(): array
    {
        $int = static fn (): Column => Column::create('c', DataType::Int);

        return [
            'another comment' => [static fn (): Column => $int()->nullable(false)->default(1), 'old', 'new'],
            'a first comment' => [$int, null, 'new'],
            'a comment taken' => [$int, 'old', ''],
            'the same comment' => [$int, 'same', 'same'],
            'on an identity' => [static fn (): Column => $int()->autoIncrement(), 'old', 'new'],
            'on a primary key' => [static fn (): Column => $int()->primaryKey(), 'old', 'new'],
            'on a generated column, before 17' => [static fn (): Column => $int()->generatedAs(Expression::ref('a'), stored: true), 'old', 'new'],
        ];
    }

    /**
     * The operations around a comment alone share one ALTER TABLE, and it names the table as renamed
     * after a rename, as any other comment does.
     */
    public function testACommentAloneSplitsNoAlterTable(): void
    {
        $commented = static fn (string $name): Column => Column::create($name, DataType::Int)->comment($name);

        $this->assertSame([
            'ALTER TABLE "t" DROP COLUMN "x", DROP COLUMN "y"',
            'COMMENT ON COLUMN "t"."a" IS \'a\'',
            'ALTER TABLE "t" RENAME TO "u"',
            'COMMENT ON COLUMN "u"."b" IS \'b\'',
        ], Table::alter('t')
            ->dropColumn('x')
            ->modifyColumn($commented('a'), from: Column::create('a', DataType::Int))
            ->dropColumn('y')
            ->renameTo('u')
            ->modifyColumn($commented('b'), from: Column::create('b', DataType::Int))
            ->toStatements(new PostgresDialect()));
    }

    /**
     * A comment beside another change, or one whose column is not known to stay as it was, keeps the
     * ALTER TABLE, and a change that gives no comment is one whatever it changes.
     *
     * @param Closure(): Column  $column
     * @param Closure(): ?Column $from
     * @param list<string>       $statements
     */
    #[DataProvider('commentAccompaniedProvider')]
    public function testAColumnThatChangesBeyondItsCommentKeepsItsAlterTable(Closure $column, Closure $from, array $statements): void
    {
        $this->assertSame($statements, Table::alter('t')->modifyColumn($column(), $from())->toStatements(new PostgresDialect()));
    }

    /** @return array<string, array{Closure(): Column, Closure(): ?Column, list<string>}> */
    public static function commentAccompaniedProvider(): array
    {
        $int = static fn (): Column => Column::create('c', DataType::Int);
        $comment = 'COMMENT ON COLUMN "t"."c" IS \'c\'';

        return [
            'a default' => [
                static fn (): Column => $int()->default(1)->comment('c'),
                $int,
                ['ALTER TABLE "t" ALTER COLUMN "c" DROP NOT NULL, ALTER COLUMN "c" SET DEFAULT 1', $comment],
            ],
            'a type' => [
                static fn (): Column => $int()->comment('c'),
                static fn (): Column => Column::create('c', DataType::BigInt)->comment('c'),
                ['ALTER TABLE "t" ALTER COLUMN "c" TYPE INT, ALTER COLUMN "c" DROP NOT NULL, ALTER COLUMN "c" DROP DEFAULT', $comment],
            ],
            'a column not given as it was' => [
                static fn (): Column => $int()->comment('c'),
                static fn (): ?Column => null,
                ['ALTER TABLE "t" ALTER COLUMN "c" TYPE INT, ALTER COLUMN "c" DROP NOT NULL, ALTER COLUMN "c" DROP DEFAULT', $comment],
            ],
            'a column given as PostgreSQL has none' => [
                static fn (): Column => $int()->comment('c'),
                static fn (): Column => $int()->length(11)->comment('c'),
                ['ALTER TABLE "t" ALTER COLUMN "c" TYPE INT, ALTER COLUMN "c" DROP NOT NULL, ALTER COLUMN "c" DROP DEFAULT', $comment],
            ],
            'no comment, and nothing else' => [
                $int,
                static fn (): Column => $int()->comment('c'),
                ['ALTER TABLE "t" ALTER COLUMN "c" DROP NOT NULL, ALTER COLUMN "c" DROP DEFAULT'],
            ],
        ];
    }

    /** What ALTER COLUMN cannot do of a column stays refused beside its comment. */
    public function testAnIdentityMadeBesideACommentIsRefused(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL cannot make id an identity or a primary key through ALTER COLUMN.');

        Table::alter('t')->modifyColumn(Column::create('id', DataType::Int)->autoIncrement()->comment('new'), from: Column::create('id', DataType::Int)->nullable(false))->toStatements(new PostgresDialect());
    }

    /**
     * MariaDB's MODIFY COLUMN drops a comment it does not restate; PostgreSQL keeps a comment apart
     * from the definition, so a column redefined without one keeps the one it has.
     */
    public function testModifyColumnLeavesTheCommentAloneUnlessItGivesOne(): void
    {
        $this->assertSame(
            ['ALTER TABLE "t" ALTER COLUMN "a" TYPE BIGINT, ALTER COLUMN "a" DROP NOT NULL, ALTER COLUMN "a" DROP DEFAULT'],
            Table::alter('t')->modifyColumn(Column::create('a', DataType::BigInt))->toStatements(new PostgresDialect())
        );
    }

    /**
     * PostgreSQL has neither clause. One beside an index or a comment alone is refused too, whose own
     * statements, no ALTER TABLE among them, would leave it out without a word.
     *
     * @param Closure(): string $render
     */
    #[DataProvider('clauseProvider')]
    public function testALockAndAnAlgorithmAreRefused(Closure $render): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL has neither LOCK nor ALGORITHM on ALTER TABLE; drop lock() and algorithm() from the one of rep.t.');

        $render();
    }

    /** @return array<string, array{Closure(): string}> */
    public static function clauseProvider(): array
    {
        $alter = static fn (): Table => Table::alter('rep.t');
        $statements = static fn (Table $table): string => implode('; ', $table->toStatements(new PostgresDialect()));

        return [
            'a lock' => [static fn (): string => $alter()->dropColumn('a')->lock(AlterLock::Default)->toSql(new PostgresDialect())],
            'an algorithm' => [static fn (): string => $alter()->dropColumn('a')->algorithm(AlterAlgorithm::Default)->toSql(new PostgresDialect())],
            'a lock, in statements of their own' => [static fn (): string => $statements($alter()->dropColumn('a')->renameTo('u')->lock(AlterLock::None))],
            'a lock beside an index alone' => [static fn (): string => $statements($alter()->index(Index::create('ix')->columns(['a']))->lock(AlterLock::None))],
            'an algorithm beside a comment alone' => [static fn (): string => $statements($alter()->comment('x')->algorithm(AlterAlgorithm::Instant))],
        ];
    }

    /**
     * A comment is refused where it would be part of one statement, which PostgreSQL has no form of.
     *
     * @param Closure(): string $render
     */
    #[DataProvider('commentInTableProvider')]
    public function testACommentInsideAStatementIsRefused(Closure $render, string $name): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage("PostgreSQL takes a comment only in a COMMENT ON of its own, which Table::toStatements() gives the comment of {$name}.");

        $render();
    }

    /** @return array<string, array{Closure(): string, string}> */
    public static function commentInTableProvider(): array
    {
        $commented = static fn (): Column => Column::create('a', DataType::Int)->comment('a');

        return [
            "a table's, in CREATE TABLE" => [static fn (): string => Table::create('t')->column(Column::create('a', DataType::Int))->comment('t')->toSql(new PostgresDialect()), 't'],
            "a column's, in CREATE TABLE" => [static fn (): string => Table::create('t')->column($commented())->toSql(new PostgresDialect()), 'a'],
            "a column's, in its definition" => [static fn (): string => $commented()->toSql(new PostgresDialect()), 'a'],
            "a table's, in ALTER TABLE" => [static fn (): string => Table::alter('t')->comment('t')->toSql(new PostgresDialect()), 't'],
            "a column's, added" => [static fn (): string => Table::alter('t')->addColumn($commented())->toSql(new PostgresDialect()), 'a'],
            "a column's, modified" => [static fn (): string => Table::alter('t')->modifyColumn($commented())->toSql(new PostgresDialect()), 'a'],
        ];
    }

    public function testAnAlterTableOfIndexesAloneIsTheirStatements(): void
    {
        $this->assertSame(
            ['CREATE INDEX "i" ON "rep"."t" ("a")', 'CREATE UNIQUE INDEX "u" ON "rep"."t" ("b")'],
            Table::alter('rep.t')->index(Index::create('i')->columns(['a']))->index(Index::create('u')->columns(['b'])->unique())->toStatements(new PostgresDialect())
        );
        $this->assertSame(['ALTER TABLE "t" RENAME TO "u"'], Table::alter('t')->renameTo('u')->toStatements(new PostgresDialect()));
        $this->assertSame(['DROP TABLE IF EXISTS "t" CASCADE'], Table::drop('t')->ifExists()->cascade()->toStatements(new PostgresDialect()));
    }

    /**
     * An index that a table cannot hold is refused as a statement of its own, as inside one.
     *
     * @param Closure(): Table $table
     */
    #[DataProvider('foreignIndexProvider')]
    public function testAnIndexATableCannotHoldIsRefusedApartToo(Closure $table, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $table()->toStatements(new PostgresDialect());
    }

    /** @return array<string, array{Closure(): Table, string}> */
    public static function foreignIndexProvider(): array
    {
        $other = 'Index i belongs to table users, not to orders.';

        return [
            'of another table, in CREATE' => [static fn (): Table => Table::create('orders')->index(Index::create('i')->table('users')->columns(['a'])), $other],
            'of another table, in ALTER' => [static fn (): Table => Table::alter('orders')->index(Index::create('i')->table('users')->columns(['a'])), $other],
            'that drops, in CREATE' => [static fn (): Table => Table::create('orders')->index(Index::drop('i')), 'Index i drops an index, which a table definition cannot hold.'],
            'that drops, in ALTER' => [static fn (): Table => Table::alter('orders')->index(Index::drop('i')), 'Index i drops an index, which a table definition cannot hold.'],
            'dropped, of another table' => [static fn (): Table => Table::alter('orders')->dropIndex(Index::drop('i')->table('users')), $other],
        ];
    }

    /**
     * An index dropped in ALTER TABLE is a DROP INDEX of its own, in the schema of the table as the
     * operations before it leave it, and drops as the index it is given does: guarded, concurrently,
     * with CASCADE.
     */
    public function testAnIndexDroppedInAlterTableIsADropIndexOfItsOwn(): void
    {
        $this->assertSame(
            [
                'DROP INDEX CONCURRENTLY IF EXISTS "rep"."ix"',
                'ALTER TABLE "rep"."t" ADD COLUMN "b" INT NULL',
                'ALTER TABLE "rep"."t" RENAME TO "u"',
                'DROP INDEX "rep"."iy" CASCADE',
            ],
            Table::alter('rep.t')
                ->dropIndex(Index::drop('ix')->ifExists()->concurrently())
                ->addColumn(Column::create('b', DataType::Int))
                ->renameTo('u')
                ->dropIndex(Index::drop('iy')->table('rep.t')->cascade())
                ->toStatements(new PostgresDialect())
        );
        $this->assertSame(['DROP INDEX "ix"'], Table::alter('t')->dropIndex('ix')->toStatements(new PostgresDialect()));
    }

    public function testAnIndexDroppedInAlterTableIsRefusedInOneStatement(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL has no DROP INDEX inside ALTER TABLE; toStatements() gives ix a DROP INDEX of its own.');

        Table::alter('t')->dropIndex('ix')->toSql(new PostgresDialect());
    }

    public function testStatementsLeaveTheTableAsItWas(): void
    {
        $index = Index::create('i')->columns(['a']);
        $column = Column::create('a', DataType::Int)->comment('a');
        $created = Table::create('t')->column($column)->index($index)->comment('t')->ifNotExists();
        $altered = Table::alter('t')->renameTo('u')->index($index)->addColumn($column)->modifyColumn($column);
        $created->toStatements(new PostgresDialect());
        $altered->toStatements(new PostgresDialect());

        $this->assertSame('', $index->table);
        $this->assertFalse($index->ifNotExists);
        $this->assertSame('a', $column->comment);
        $this->assertSame("CREATE TABLE IF NOT EXISTS `t` (`a` INT NULL COMMENT 'a', INDEX `i` (`a`)) COMMENT 't'", (string) $created);
        $this->assertSame("ALTER TABLE `t` RENAME TO `u`, ADD INDEX `i` (`a`), ADD COLUMN `a` INT NULL COMMENT 'a', MODIFY COLUMN `a` INT NULL COMMENT 'a'", (string) $altered);
    }

    public function testTheOtherDialectsKeepTheirDdl(): void
    {
        $column = static fn (): Column => Column::create('id', DataType::Int)->length(11)->autoIncrement();

        $this->assertSame('`id` INT(11) NULL AUTO_INCREMENT', $column()->toSql(new DefaultDialect()));
        $this->assertSame('`id` INT(11) NULL AUTO_INCREMENT', $column()->toSql(new MariaDbDialect()));
        $this->assertSame('ALTER TABLE `t` MODIFY COLUMN `r` DOUBLE NULL', Table::alter('t')->modifyColumn(Column::create('r', DataType::Double))->toSql(new MariaDbDialect()));
    }
}
