<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\InsertRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Stringable;

/**
 * @internal
 */
#[CoversClass(PostgresDialect::class)]
#[CoversClass(Postgres15Dialect::class)]
#[CoversClass(InsertRenderer::class)]
#[CoversClass(TableRenderer::class)]
final class PostgresDialectTest extends TestCase
{
    public function testQuoteValueQuotesAStringable(): void
    {
        $value = new class implements Stringable {
            public function __toString(): string
            {
                return "it's";
            }
        };

        $this->assertSame("'it''s'", new PostgresDialect()->quoteValue($value));
    }

    public function testQuoteValueRefusesWhatItCannotQuote(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot quote a value of type array.');

        new PostgresDialect()->quoteValue(['a']);
    }

    public function testIdentifierUsesDoubleQuotes(): void
    {
        $dialect = new PostgresDialect();
        $this->assertSame('"name"', $dialect->quoteIdentifier('name'));
        $this->assertSame('"users"."id"', $dialect->quoteIdentifier('users.id'));
        $this->assertSame('*', $dialect->quoteIdentifier('*'));
    }

    public function testValueOnlyEscapesSingleQuote(): void
    {
        $dialect = new PostgresDialect();
        $this->assertSame("'it''s'", $dialect->quoteValue("it's"));
        $this->assertSame("'a\\b'", $dialect->quoteValue('a\b'));
    }

    public function testSelectUsesDoubleQuotedIdentifiers(): void
    {
        $sql = Select::create()
            ->select('id')
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, 1))
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame('SELECT "id" FROM "users" WHERE ("id" = 1)', $sql);
    }

    public function testInsertRejectsOnDuplicateKeyUpdate(): void
    {
        $insert = Insert::create()
            ->into('users')
            ->columns('id')
            ->values(1)
            ->onDuplicateKeyUpdate('id', Expression::raw('1'))
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $insert->toSql(new PostgresDialect());
    }

    public function testCreateTableRefusesAnIndex(): void
    {
        $table = Table::create('orders')
            ->column(Column::create('user_id', DataType::Int))
            ->index(Index::create('idx_user')->columns(['user_id']))
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL has no index inside CREATE or ALTER TABLE; create idx_user with Index::create() instead.');

        $table->toSql(new PostgresDialect());
    }

    public function testAlterTableRefusesAnIndexOnEveryVersion(): void
    {
        $this->expectException(UnsupportedFeatureException::class);

        Table::alter('orders')->index(Index::create('idx_user')->columns(['user_id']))->toSql(new Postgres15Dialect());
    }

    public function testCreateTableWithoutAnIndexStillRenders(): void
    {
        $sql = Table::create('orders')->column(Column::create('user_id', DataType::Int))->toSql(new PostgresDialect());

        $this->assertSame('CREATE TABLE "orders" ("user_id" INT NULL)', $sql);
    }

    public function testTheIndexRendersOnItsOwn(): void
    {
        $sql = Index::create('idx_user')->table('orders')->columns(['user_id'])->toSql(new PostgresDialect());

        $this->assertSame('CREATE INDEX "idx_user" ON "orders" ("user_id")', $sql);
    }

    public function testQuoteValueRendersNull(): void
    {
        $this->assertSame('NULL', new PostgresDialect()->quoteValue(null));
    }
}
