<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\DeleteRenderer105;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\InsertRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\InsertRenderer105;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UpdateRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UpdateRenderer105;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Update;

/**
 * @internal
 */
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(MariaDb105Dialect::class)]
#[CoversClass(InsertRenderer::class)]
#[CoversClass(InsertRenderer105::class)]
#[CoversClass(UpdateRenderer::class)]
#[CoversClass(UpdateRenderer105::class)]
#[CoversClass(DeleteRenderer::class)]
#[CoversClass(DeleteRenderer105::class)]
#[CoversClass(TableRenderer::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer::class)]
final class MariaDbDialectTest extends TestCase
{
    public function testInsertWithReturningRejectedOnBaseDialect(): void
    {
        $insert = Insert::create()
            ->into('users')
            ->columns('id')
            ->values(1)
            ->returning('id')
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $insert->toSql(new MariaDbDialect());
    }

    public function testInsertWithReturningAcceptedOnMariaDb105(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id')
            ->values(1)
            ->returning('id')
            ->toSql(new MariaDb105Dialect())
        ;

        $this->assertStringContainsString('RETURNING', $sql);
    }

    public function testUpdateWithReturningAcceptedOnMariaDb105(): void
    {
        $sql = Update::create()
            ->table('users')
            ->set('name', 'x')
            ->returning('id')
            ->toSql(new MariaDb105Dialect())
        ;

        $this->assertStringContainsString('RETURNING', $sql);
    }

    public function testDeleteWithReturningAcceptedOnMariaDb105(): void
    {
        $sql = Delete::create()
            ->from('users')
            ->returning('id')
            ->toSql(new MariaDb105Dialect())
        ;

        $this->assertStringContainsString('RETURNING', $sql);
    }

    public function testUpdateFromRejected(): void
    {
        $update = Update::create()
            ->table('users', 'u')
            ->set('name', 'x')
            ->from('audit', 'a')
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $update->toSql(new MariaDbDialect());
    }

    public function testDeleteUsingRejected(): void
    {
        $delete = Delete::create()
            ->from('users', 'u')
            ->using('audit', 'a')
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $delete->toSql(new MariaDbDialect());
    }

    public function testInsertOnDuplicateKeyUpdateStillSupported(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(1, 'a')
            ->onDuplicateKeyUpdate('name', Expression::raw('VALUES(name)'))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $sql);
    }

    public function testCreateTableKeepsItsIndexesInsideTheDefinition(): void
    {
        $sql = Table::create('orders')
            ->column(Column::create('user_id', DataType::Int))
            ->index(Index::create('idx_user')->columns(['user_id']))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('CREATE TABLE `orders` (`user_id` INT NULL, INDEX `idx_user` (`user_id`))', $sql);
    }

    public function testAlterTableAddsAnIndex(): void
    {
        $sql = Table::alter('orders')->index(Index::create('idx_user')->columns(['user_id']))->toSql(new MariaDbDialect());

        $this->assertSame('ALTER TABLE `orders` ADD INDEX `idx_user` (`user_id`)', $sql);
    }

    public function testDeleteWithReturningRejectedOnBaseDialect(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('MariaDB before 10.5 does not support RETURNING on DELETE.');

        Delete::create()->from('t')->returning('id')->toSql(new MariaDbDialect());
    }

    public function testDeleteWithoutReturningRendersOnBaseDialect(): void
    {
        $this->assertSame('DELETE FROM `t`', Delete::create()->from('t')->toSql(new MariaDbDialect()));
    }

    public function testUpdateWithReturningRejectedOnBaseDialect(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('MariaDB does not support RETURNING on UPDATE.');

        Update::create()->table('t')->set('a', 1)->returning('id')->toSql(new MariaDbDialect());
    }

    public function testUpdateWithoutReturningRendersOnBaseDialect(): void
    {
        $this->assertSame('UPDATE `t` SET `a` = 1', Update::create()->table('t')->set('a', 1)->toSql(new MariaDbDialect()));
    }
}
