<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\BinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ColumnRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\DeleteRenderer105;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ExcludedExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\GroupingExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\IndexRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\InsertRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\InsertRenderer105;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JoinRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\MergeRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\OrderRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SchemaRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SelectRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SetRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UpdateRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UpdateRenderer105;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidOutputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ViewRenderer;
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

    public function testUpdateWithReturningRejectedOnMariaDb105(): void
    {
        $update = Update::create()
            ->table('users')
            ->set('name', 'x')
            ->returning('id')
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('MariaDB does not support RETURNING on UPDATE.');

        $update->toSql(new MariaDb105Dialect());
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

    /** An index's name is one identifier, a dot in it included, wherever MariaDB names it (#128). */
    public function testAnIndexNameIsOneIdentifier(): void
    {
        $dialect = new MariaDbDialect();

        $this->assertSame('CREATE INDEX `rep.ix` ON `rep_t` (`a`)', Index::create('rep.ix')->table('rep.t')->columns(['a'])->toSql($dialect));
        $this->assertSame('DROP INDEX `rep.ix` ON `rep_t`', Index::drop('rep.ix')->table('rep.t')->toSql($dialect));
        $this->assertSame(
            'CREATE TABLE `rep_t` (`a` INT NULL, INDEX `rep.ix` (`a`))',
            Table::create('rep.t')->column(Column::create('a', DataType::Int))->index(Index::create('rep.ix')->columns(['a']))->toSql($dialect)
        );
        $this->assertSame('ALTER TABLE `rep_t` ADD INDEX `rep.ix` (`a`)', Table::alter('rep.t')->index(Index::create('rep.ix')->columns(['a']))->toSql($dialect));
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

    /**
     * A subclass reaches the accessor, and gets the same renderer back the second time.
     *
     * That is the contract `docs/renderers.md` gives a dialect: the accessor is what a dialect
     * overrides, so it stays protected, and it builds its renderer once.
     *
     * @param class-string $renderer
     */
    #[DataProvider('mariaDbAccessorProvider')]
    public function testEachMariaDbAccessorBuildsItsRendererOnce(string $accessor, string $renderer): void
    {
        $dialect = new class extends MariaDbDialect {
            /** @return array{mixed, mixed} */
            public function twice(string $accessor): array
            {
                return [$this->{$accessor}(), $this->{$accessor}()];
            }
        };

        [$first, $second] = $dialect->twice($accessor);

        $this->assertInstanceOf($renderer, $first);
        $this->assertSame($first, $second);
    }

    /** @return array<string, array{string, class-string}> */
    public static function mariaDbAccessorProvider(): array
    {
        return [
            'insertRenderer' => ['insertRenderer', InsertRenderer::class],
            'updateRenderer' => ['updateRenderer', UpdateRenderer::class],
            'deleteRenderer' => ['deleteRenderer', DeleteRenderer::class],
            'schemaRenderer' => ['schemaRenderer', SchemaRenderer::class],
            'tableRenderer' => ['tableRenderer', TableRenderer::class],
            'indexRenderer' => ['indexRenderer', IndexRenderer::class],
            'uniqueKeyRenderer' => ['uniqueKeyRenderer', UniqueKeyRenderer::class],
            'mergeRenderer' => ['mergeRenderer', MergeRenderer::class],
            'binaryExpressionRenderer' => ['binaryExpressionRenderer', BinaryExpressionRenderer::class],
            'columnRenderer' => ['columnRenderer', ColumnRenderer::class],
            'uuidInputExpressionRenderer' => ['uuidInputExpressionRenderer', UuidInputExpressionRenderer::class],
            'excludedExpressionRenderer' => ['excludedExpressionRenderer', ExcludedExpressionRenderer::class],
            'uuidOutputExpressionRenderer' => ['uuidOutputExpressionRenderer', UuidOutputExpressionRenderer::class],
            'selectRenderer' => ['selectRenderer', SelectRenderer::class],
            'setRenderer' => ['setRenderer', SetRenderer::class],
            'joinRenderer' => ['joinRenderer', JoinRenderer::class],
            'orderRenderer' => ['orderRenderer', OrderRenderer::class],
            'groupingExpressionRenderer' => ['groupingExpressionRenderer', GroupingExpressionRenderer::class],
            'viewRenderer' => ['viewRenderer', ViewRenderer::class],
            'sequenceRenderer' => ['sequenceRenderer', SequenceRenderer::class],
            'foreignKeyRenderer' => ['foreignKeyRenderer', ForeignKeyRenderer::class],
        ];
    }

    /**
     * A subclass reaches the accessor, and gets the same renderer back the second time.
     *
     * That is the contract `docs/renderers.md` gives a dialect: the accessor is what a dialect
     * overrides, so it stays protected, and it builds its renderer once.
     *
     * @param class-string $renderer
     */
    #[DataProvider('mariaDb105AccessorProvider')]
    public function testEachMariaDb105AccessorBuildsItsRendererOnce(string $accessor, string $renderer): void
    {
        $dialect = new class extends MariaDb105Dialect {
            /** @return array{mixed, mixed} */
            public function twice(string $accessor): array
            {
                return [$this->{$accessor}(), $this->{$accessor}()];
            }
        };

        [$first, $second] = $dialect->twice($accessor);

        $this->assertInstanceOf($renderer, $first);
        $this->assertSame($first, $second);
    }

    /** @return array<string, array{string, class-string}> */
    public static function mariaDb105AccessorProvider(): array
    {
        return [
            'insertRenderer' => ['insertRenderer', InsertRenderer105::class],
            'updateRenderer' => ['updateRenderer', UpdateRenderer105::class],
            'deleteRenderer' => ['deleteRenderer', DeleteRenderer105::class],
        ];
    }

    public function testANameWithoutASchemaIsLeftAsItIs(): void
    {
        $dialect = new MariaDbDialect();

        $this->assertSame('users', $dialect->resolveTableName('users'));
        $this->assertSame('reporting_events', $dialect->resolveTableName('reporting.events'));
    }

    public function testAPlainInsertRendersOnTheBaseDialect(): void
    {
        $this->assertSame('INSERT INTO `t` (`a`) VALUES (1)', Insert::create()->into('t')->columns('a')->values(1)->toSql(new MariaDbDialect()));
    }

    public function testReturningFlattensSchemaPrefixesOnMariaDb105(): void
    {
        $dialect = new MariaDb105Dialect();

        $this->assertSame('DELETE FROM `t` RETURNING `rep_ev`.`id`', Delete::create()->from('t')->returning('rep.ev.id')->toSql($dialect));
        $this->assertSame('INSERT INTO `t` (`a`) VALUES (1) RETURNING `rep_ev`.`id`', Insert::create()->into('t')->columns('a')->values(1)->returning('rep.ev.id')->toSql($dialect));
    }
}
