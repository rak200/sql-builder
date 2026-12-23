<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer;

/**
 * @internal
 */
#[CoversClass(Column::class)]
#[CoversClass(ColumnRenderer::class)]
#[CoversClass(Dialect::class)]
final class ColumnTest extends TestCase
{
    public function testAPrecisionAndAScaleRenderOnADecimal(): void
    {
        $this->assertSame('`p` DECIMAL(15,2) NULL', (string) Column::create('p', DataType::Decimal)->precision(15, 2));
        $this->assertSame('`p` DECIMAL(15,0) NULL', (string) Column::create('p', DataType::Decimal)->precision(15, 0));
        $this->assertSame('`p` DECIMAL(15) NULL', (string) Column::create('p', DataType::Decimal)->precision(15));
    }

    /** The precision is the length: the number a type takes first, which a time type keeps its fraction of a second in. */
    public function testAPrecisionIsTheLengthOfTheColumn(): void
    {
        $column = Column::create('at', DataType::Timestamp)->precision(3);

        $this->assertSame('`at` TIMESTAMP(3) NULL', (string) $column);
        $this->assertSame(3, $column->length);
        $this->assertNull($column->scale);
        $this->assertSame('`at` TIMESTAMP(0) NULL', (string) Column::create('at', DataType::Timestamp)->precision(0));
    }

    public function testAPrecisionWithoutAScaleLeavesNone(): void
    {
        $this->assertSame('`p` DECIMAL(10) NULL', (string) Column::create('p', DataType::Decimal)->precision(15, 2)->precision(10));
    }

    public function testALengthKeepsTheScale(): void
    {
        $column = Column::create('p', DataType::Decimal)->precision(15, 2)->length(20);

        $this->assertSame('`p` DECIMAL(20,2) NULL', (string) $column);
        $this->assertSame(2, $column->scale);
    }

    public function testTheConstructorTakesAScale(): void
    {
        $this->assertSame('`p` DECIMAL(15,2) NOT NULL', (string) new Column('p', DataType::Decimal, 15, false, null, false, false, 2));
    }

    public function testAScaleOnAnotherTypeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A scale goes on a DECIMAL column alone, and name is VARCHAR.');

        (string) Column::create('name', DataType::VarChar)->precision(20, 2);
    }

    public function testAScaleWithoutAPrecisionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('p has a scale and no precision; set both with precision().');

        (string) Column::create('p', DataType::Decimal)->precision(15, 2)->length(null);
    }

    /**
     * MariaDB 10.4 to 13.1 read `DECIMAL(0)` and `DECIMAL(0,0)` as `DECIMAL(10,0)`, and PostgreSQL
     * 17 rejects them, so neither renders, whichever method set it.
     *
     * @param Closure(): Column $column
     */
    #[DataProvider('zeroPrecisionProvider')]
    public function testADecimalPrecisionOfZeroIsRefused(Closure $column): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MariaDB reads DECIMAL(0) as DECIMAL(10), and PostgreSQL rejects it; give p a precision of 1 or more.');

        (string) $column();
    }

    /** @return array<string, array{Closure(): Column}> */
    public static function zeroPrecisionProvider(): array
    {
        return [
            'a precision' => [static fn (): Column => Column::create('p', DataType::Decimal)->precision(0)],
            'a precision and a scale' => [static fn (): Column => Column::create('p', DataType::Decimal)->precision(0, 0)],
            'a length' => [static fn (): Column => Column::create('p', DataType::Decimal)->length(0)],
        ];
    }

    public function testMinimalColumnRendersNullable(): void
    {
        $this->assertSame('`id` BIGINT NULL', (string) Column::create('id', DataType::BigInt));
    }

    public function testLengthIsEmittedInParens(): void
    {
        $sql = (string) Column::create('email', DataType::VarChar)->length(255);

        $this->assertSame('`email` VARCHAR(255) NULL', $sql);
    }

    public function testNotNull(): void
    {
        $sql = (string) Column::create('id', DataType::Int)->nullable(false);

        $this->assertSame('`id` INT NOT NULL', $sql);
    }

    public function testDefaultQuotesStringValue(): void
    {
        $sql = (string) Column::create('country', DataType::VarChar)->length(2)->default('BR');

        $this->assertSame("`country` VARCHAR(2) NULL DEFAULT 'BR'", $sql);
    }

    public function testDefaultPassesThroughExpressions(): void
    {
        $sql = (string) Column::create('created_at', DataType::DateTime)->default(Expression::raw('CURRENT_TIMESTAMP'));

        $this->assertSame('`created_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP', $sql);
    }

    public function testAutoIncrement(): void
    {
        $sql = (string) Column::create('id', DataType::Int)->nullable(false)->autoIncrement();

        $this->assertSame('`id` INT NOT NULL AUTO_INCREMENT', $sql);
    }

    public function testPrimaryKeyFlag(): void
    {
        $sql = (string) Column::create('id', DataType::Int)->nullable(false)->primaryKey();

        $this->assertSame('`id` INT NOT NULL PRIMARY KEY', $sql);
    }

    public function testAPrimaryKeyIsNotNullWhateverTheColumnDeclares(): void
    {
        $key = Column::create('id', DataType::Int)->nullable()->primaryKey();

        $this->assertSame('`id` INT NOT NULL PRIMARY KEY', (string) $key);
        $this->assertSame('`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY', (string) (clone $key)->autoIncrement());
        $this->assertSame('`id` INT NULL', (string) $key->primaryKey(false));
    }

    public function testSequenceDefaultEmitsTheNextValue(): void
    {
        $seq = Sequence::create('order_id_seq');
        $sql = (string) Column::create('id', DataType::BigInt)->nullable(false)->sequence($seq);

        $this->assertSame('`id` BIGINT NOT NULL DEFAULT NEXT VALUE FOR `order_id_seq`', $sql);
    }

    public function testNameAndTypeCanChangeAfterCreation(): void
    {
        $this->assertSame('`b` BIGINT NULL', (string) Column::create('a', DataType::Int)->name('b')->type(DataType::BigInt));
    }

    public function testNullableWithoutAnArgumentMakesTheColumnNullableAgain(): void
    {
        $this->assertSame('`a` INT NULL', (string) Column::create('a', DataType::Int)->nullable(false)->nullable());
    }

    public function testAColumnIsWrittenUntilItIsGenerated(): void
    {
        $column = Column::create('b', DataType::Int);

        $this->assertNull($column->generatedAs);
        $this->assertFalse($column->stored);
    }

    public function testAGeneratedColumnIsVirtualUnlessStored(): void
    {
        $virtual = Column::create('b', DataType::Int)->generatedAs(Expression::add('a', 1));
        $stored = Column::create('b', DataType::Int)->generatedAs(Expression::add('a', 1), stored: true);

        $this->assertSame('`b` INT NULL GENERATED ALWAYS AS ((`a` + 1)) VIRTUAL', (string) $virtual);
        $this->assertSame('`b` INT NULL GENERATED ALWAYS AS ((`a` + 1)) STORED', (string) $stored);
        $this->assertFalse($virtual->stored);
        $this->assertTrue($stored->stored);
    }

    public function testAGeneratedColumnGoesBetweenItsNullabilityAndItsPrimaryKey(): void
    {
        $this->assertSame(
            '`b` INT NOT NULL GENERATED ALWAYS AS (`a`) STORED PRIMARY KEY',
            (string) Column::create('b', DataType::Int)->nullable(false)->primaryKey()->generatedAs(Expression::ref('a'), stored: true)
        );
    }

    public function testNullMakesAGeneratedColumnWrittenAgain(): void
    {
        $column = Column::create('b', DataType::Int)->generatedAs(Expression::ref('a'), stored: true)->generatedAs(null);

        $this->assertNull($column->generatedAs);
        $this->assertFalse($column->stored);
        $this->assertSame('`b` INT NULL', (string) $column);
    }

    public function testTheConstructorTakesAGeneratedExpression(): void
    {
        $this->assertSame(
            '`b` INT NULL GENERATED ALWAYS AS (`a`) STORED',
            (string) new Column('b', DataType::Int, null, true, null, false, false, null, Expression::ref('a'), true)
        );
    }

    public function testAColumnHasNoCommentUntilItIsGivenOne(): void
    {
        $this->assertNull(Column::create('a', DataType::Int)->comment);
    }

    /** The comment is the last clause, and a quote and a backslash in it are escaped as any string is. */
    public function testACommentGoesLastInTheDefinition(): void
    {
        $this->assertSame(
            "`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY COMMENT 'The row''s \\\\ key'",
            (string) Column::create('id', DataType::Int)->nullable(false)->autoIncrement()->primaryKey()->comment("The row's \\ key")
        );
        $this->assertSame(
            "`b` INT NULL GENERATED ALWAYS AS (`a`) VIRTUAL COMMENT 'x'",
            (string) Column::create('b', DataType::Int)->generatedAs(Expression::ref('a'))->comment('x')
        );
    }

    public function testAnEmptyCommentRendersAsOne(): void
    {
        $this->assertSame("`a` INT NULL COMMENT ''", (string) Column::create('a', DataType::Int)->comment(''));
    }

    public function testNullTakesTheCommentOff(): void
    {
        $column = Column::create('a', DataType::Int)->comment('x')->comment(null);

        $this->assertNull($column->comment);
        $this->assertSame('`a` INT NULL', (string) $column);
    }

    public function testTheConstructorTakesAComment(): void
    {
        $this->assertSame("`a` INT NULL COMMENT 'x'", (string) new Column('a', DataType::Int, comment: 'x'));
    }

    /**
     * MariaDB 10.4 to 13.1, PostgreSQL 14, 16, 17 and 18 and SQLite 3.40, 3.46 and 3.54 reject a
     * default and an auto-increment beside a generated column, so neither renders, in whichever order
     * it was set.
     *
     * @param Closure(): Column $column
     */
    #[DataProvider('generatedWithAValueProvider')]
    public function testAGeneratedColumnTakesNoValueOfItsOwn(Closure $column, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (string) $column();
    }

    /** @return array<string, array{Closure(): Column, string}> */
    public static function generatedWithAValueProvider(): array
    {
        $default = 'A generated column takes no default; drop the default of b or its generatedAs().';
        $autoIncrement = 'A generated column takes no auto-increment; drop autoIncrement() or generatedAs() from b.';

        return [
            'a default' => [static fn (): Column => Column::create('b', DataType::Int)->default(0)->generatedAs(Expression::ref('a')), $default],
            'a default set after' => [static fn (): Column => Column::create('b', DataType::Int)->generatedAs(Expression::ref('a'), stored: true)->default(Expression::raw('NOW()')), $default],
            'an auto-increment' => [static fn (): Column => Column::create('b', DataType::Int)->autoIncrement()->generatedAs(Expression::ref('a')), $autoIncrement],
            'an auto-increment set after' => [static fn (): Column => Column::create('b', DataType::Int)->generatedAs(Expression::ref('a'), stored: true)->autoIncrement(), $autoIncrement],
        ];
    }
}
