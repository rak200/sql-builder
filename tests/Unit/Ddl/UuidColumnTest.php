<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer;

/**
 * @internal
 */
#[CoversClass(Column::class)]
#[CoversClass(ColumnRenderer::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ColumnRenderer::class)]
final class UuidColumnTest extends TestCase
{
    public function testDefaultDialectEmitsUuidType(): void
    {
        $column = Column::create('id', DataType::Uuid);

        $this->assertSame('`id` UUID NULL', $column->toSql(new DefaultDialect()));
    }

    public function testPostgresDialectEmitsUuidType(): void
    {
        $column = Column::create('id', DataType::Uuid);

        $this->assertSame('"id" UUID NULL', $column->toSql(new PostgresDialect()));
    }

    public function testMariaDbDialectRewritesUuidToBinary16(): void
    {
        $column = Column::create('id', DataType::Uuid);

        $this->assertSame('`id` BINARY(16) NULL', $column->toSql(new MariaDbDialect()));
    }

    public function testMariaDbPreservesNotNullAndPrimaryKeyOnUuidColumn(): void
    {
        $column = Column::create('id', DataType::Uuid)
            ->nullable(false)
            ->primaryKey()
        ;

        $this->assertSame(
            '`id` BINARY(16) NOT NULL PRIMARY KEY',
            $column->toSql(new MariaDbDialect())
        );
    }

    /** A UUID's size is checked on MariaDB as on every other dialect, then dropped, as `BINARY(16)` takes none. */
    public function testMariaDbChecksTheSizeOfAUuidAndDropsIt(): void
    {
        $this->assertSame('`id` BINARY(16) NULL', Column::create('id', DataType::Uuid)->length(36)->toSql(new MariaDbDialect()));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A scale goes on a DECIMAL column alone, and id is UUID.');

        Column::create('id', DataType::Uuid)->precision(36, 2)->toSql(new MariaDbDialect());
    }

    public function testMariaDbDoesNotRemapOtherTypes(): void
    {
        $column = Column::create('email', DataType::VarChar)->length(255);

        $this->assertSame(
            '`email` VARCHAR(255) NULL',
            $column->toSql(new MariaDbDialect())
        );
    }
}
