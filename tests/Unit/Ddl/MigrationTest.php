<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
use Rak200\SqlBuilder\Ddl\Migration;
use Rak200\SqlBuilder\Ddl\Reversible;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

/**
 * @internal
 */
#[CoversClass(Migration::class)]
final class MigrationTest extends TestCase
{
    public function testDownReversesEachStatementOfUpTheLastFirst(): void
    {
        $this->assertSame(
            ['ALTER TABLE "orders" DROP COLUMN "total"', 'DROP INDEX "ix_orders_user"', 'DROP TABLE "orders"', 'DROP SEQUENCE "seq"'],
            array_map(static fn (Reversible $statement): string => $statement->toSql(new PostgresDialect()), self::orders()->down())
        );
    }

    /** A table renders as the statements it takes, which on PostgreSQL give its comment one of its own. */
    public function testUpStatementsRenderEachStatementInTheOrderItRuns(): void
    {
        $this->assertSame([
            'CREATE SEQUENCE "seq"',
            'CREATE TABLE "orders" ("id" INT NOT NULL, "user_id" INT NULL)',
            "COMMENT ON TABLE \"orders\" IS 'Orders'",
            'CREATE INDEX "ix_orders_user" ON "orders" ("user_id")',
            'ALTER TABLE "orders" ADD COLUMN "total" INT NULL',
        ], self::orders()->upStatements(new PostgresDialect()));
    }

    public function testDownStatementsRenderTheReverse(): void
    {
        $this->assertSame(
            ['ALTER TABLE "orders" DROP COLUMN "total"', 'DROP INDEX "ix_orders_user"', 'DROP TABLE "orders"', 'DROP SEQUENCE "seq"'],
            self::orders()->downStatements(new PostgresDialect())
        );
    }

    public function testAStatementThatCannotBeReversedRefusesTheDerivedDown(): void
    {
        $migration = new class extends Migration {
            public function up(): array
            {
                return [Table::create('t')->column(Column::create('id', DataType::Int)), Table::drop('legacy')];
            }
        };

        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('DROP TABLE holds no definition of legacy, so it cannot be reversed.');

        $migration->downStatements(new PostgresDialect());
    }

    public function testADownWrittenByHandIsTheOneRendered(): void
    {
        $migration = new class extends Migration {
            public function up(): array
            {
                return [Table::drop('legacy')];
            }

            public function down(): array
            {
                return [Table::create('legacy')->column(Column::create('id', DataType::Int))];
            }
        };

        $this->assertSame(['DROP TABLE "legacy"'], $migration->upStatements(new PostgresDialect()));
        $this->assertSame(['CREATE TABLE "legacy" ("id" INT NULL)'], $migration->downStatements(new PostgresDialect()));
    }

    private static function orders(): Migration
    {
        return new class extends Migration {
            public function up(): array
            {
                return [
                    Sequence::create('seq'),
                    Table::create('orders')
                        ->column(Column::create('id', DataType::Int)->nullable(false))
                        ->column(Column::create('user_id', DataType::Int))
                        ->comment('Orders'),
                    Index::create('ix_orders_user')->table('orders')->columns(['user_id']),
                    Table::alter('orders')->addColumn(Column::create('total', DataType::Int)),
                ];
            }
        };
    }
}
