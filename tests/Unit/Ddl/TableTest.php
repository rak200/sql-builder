<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Collections\Vector;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer;
use ReflectionProperty;

/**
 * @internal
 */
#[CoversClass(Table::class)]
#[CoversClass(TableRenderer::class)]
final class TableTest extends TestCase
{
    public function testCreateTableEmitsKeywordAndQuotedName(): void
    {
        $sql = (string) Table::create('users');

        $this->assertStringStartsWith('CREATE TABLE ', $sql);
        $this->assertStringContainsString('users', $sql);
    }

    public function testCreateTableIncludesColumnDefinitions(): void
    {
        $sql = (string) Table::create('users')
            ->column(Column::create('id', DataType::BigInt))
            ->column(Column::create('name', DataType::VarChar)->length(100))
        ;

        $this->assertStringContainsString('`id` BIGINT NULL', $sql);
        $this->assertStringContainsString('`name` VARCHAR(100) NULL', $sql);
    }

    public function testColumnsPluralAcceptsMultipleColumns(): void
    {
        $sql = (string) Table::create('t')
            ->columns(
                Column::create('a', DataType::Int),
                Column::create('b', DataType::Int)
            )
        ;

        $this->assertStringContainsString('`a` INT NULL', $sql);
        $this->assertStringContainsString('`b` INT NULL', $sql);
    }

    public function testCreateTableIncludesConstraint(): void
    {
        $sql = (string) Table::create('users')
            ->column(Column::create('id', DataType::Int))
            ->constraint(PrimaryKey::create()->columns(['id']))
        ;

        $this->assertStringContainsString('PRIMARY KEY (`id`)', $sql);
    }

    public function testAlterAddColumn(): void
    {
        $sql = (string) Table::alter('users')->addColumn(Column::create('age', DataType::Int));

        $this->assertStringStartsWith('ALTER TABLE ', $sql);
        $this->assertStringContainsString('ADD COLUMN `age` INT NULL', $sql);
    }

    public function testAlterDropColumn(): void
    {
        $sql = (string) Table::alter('users')->dropColumn('legacy');

        $this->assertStringContainsString('DROP COLUMN', $sql);
        $this->assertStringContainsString('legacy', $sql);
    }

    public function testAlterRenameColumn(): void
    {
        $sql = (string) Table::alter('users')->renameColumn('email', 'email_address');

        $this->assertStringContainsString('RENAME COLUMN', $sql);
        $this->assertStringContainsString('email', $sql);
        $this->assertStringContainsString('email_address', $sql);
    }

    public function testAlterRenameTo(): void
    {
        $sql = (string) Table::alter('old')->renameTo('new');

        $this->assertStringContainsString('RENAME TO', $sql);
        $this->assertStringContainsString('new', $sql);
    }

    public function testAlterModifyColumn(): void
    {
        $sql = (string) Table::alter('users')
            ->modifyColumn(Column::create('email', DataType::VarChar)->length(320))
        ;

        $this->assertStringContainsString('MODIFY COLUMN `email` VARCHAR(320) NULL', $sql);
    }

    public function testAlterDropConstraint(): void
    {
        $sql = (string) Table::alter('users')->dropConstraint('pk_users');

        $this->assertStringContainsString('DROP CONSTRAINT', $sql);
        $this->assertStringContainsString('pk_users', $sql);
    }

    public function testAlterWithoutOperationsThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) Table::alter('users');
    }

    public function testAlterOnlyMethodsRejectCreateMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Table::create('users')->dropColumn('id');
    }

    public function testAlterCombinesMultipleOperationsWithCommas(): void
    {
        $sql = (string) Table::alter('users')
            ->addColumn(Column::create('a', DataType::Int))
            ->addColumn(Column::create('b', DataType::Int))
        ;

        $this->assertStringContainsString('ADD COLUMN `a` INT NULL, ADD COLUMN `b` INT NULL', $sql);
    }

    public function testCreateRendersItsIndexesInsideTheDefinition(): void
    {
        $sql = (string) Table::create('orders')
            ->column(Column::create('user_id', DataType::Int))
            ->index(Index::create('idx_user')->columns(['user_id']))
            ->index(Index::create('uq_ref')->columns(['ref', 'day'])->unique())
        ;

        $this->assertSame(
            'CREATE TABLE `orders` (`user_id` INT NULL, INDEX `idx_user` (`user_id`), UNIQUE INDEX `uq_ref` (`ref`, `day`))',
            $sql
        );
    }

    public function testIndexesAddsEachOneAsIndexDoes(): void
    {
        $first = Index::create('idx_user')->columns(['user_id']);
        $second = Index::create('idx_day')->columns(['day']);

        $this->assertSame(
            (string) Table::create('orders')->index($first)->index($second),
            (string) Table::create('orders')->indexes($first, $second)
        );
    }

    public function testAnIndexNamingItsOwnTableIsAccepted(): void
    {
        $sql = (string) Table::create('orders')->index(Index::create('idx_user')->table('orders')->columns(['user_id']));

        $this->assertSame('CREATE TABLE `orders` (INDEX `idx_user` (`user_id`))', $sql);
    }

    /** An index's name is one identifier inside a table's definition too, a dot in it included (#128). */
    public function testAnIndexNameIsOneIdentifierInsideTheDefinition(): void
    {
        $this->assertSame('CREATE TABLE `t` (INDEX `rep.ix` (`a`))', (string) Table::create('t')->index(Index::create('rep.ix')->columns(['a'])));
        $this->assertSame('ALTER TABLE `t` ADD INDEX `rep.ix` (`a`)', (string) Table::alter('t')->index(Index::create('rep.ix')->columns(['a'])));
    }

    public function testAnIndexOfAnotherTableIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Index idx_user belongs to table users, not to orders.');

        (string) Table::create('orders')->index(Index::create('idx_user')->table('users')->columns(['user_id']));
    }

    public function testAnIndexThatDropsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Index idx_user drops an index, which a table definition cannot hold.');

        (string) Table::create('orders')->index(Index::drop('idx_user'));
    }

    public function testAlterAddsAnIndexInsideTheStatement(): void
    {
        $sql = (string) Table::alter('orders')
            ->index(Index::create('idx_user')->columns(['user_id']))
            ->index(Index::create('uq_ref')->columns(['ref'])->unique())
        ;

        $this->assertSame('ALTER TABLE `orders` ADD INDEX `idx_user` (`user_id`), ADD UNIQUE INDEX `uq_ref` (`ref`)', $sql);
    }

    public function testAlterRefusesAnIndexOfAnotherTable(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (string) Table::alter('orders')->index(Index::create('idx_user')->table('users')->columns(['user_id']));
    }

    public function testNameCanChangeAfterCreation(): void
    {
        $this->assertSame('CREATE TABLE `t2` (`a` INT NULL)', (string) Table::create('t1')->name('t2')->column(Column::create('a', DataType::Int)));
    }

    public function testColumnInAlterModeAddsTheColumn(): void
    {
        $this->assertSame('ALTER TABLE `t` ADD COLUMN `a` INT NULL', (string) Table::alter('t')->column(Column::create('a', DataType::Int)));
    }

    public function testConstraintInAlterModeAddsTheConstraint(): void
    {
        $this->assertSame(
            'ALTER TABLE `t` ADD CONSTRAINT `uq` UNIQUE (`a`)',
            (string) Table::alter('t')->constraint(UniqueKey::create('uq')->columns(['a']))
        );
    }

    public function testConstraintsAddsEachOne(): void
    {
        $sql = (string) Table::create('t')
            ->column(Column::create('a', DataType::Int))
            ->constraints(PrimaryKey::create()->columns(['a']), UniqueKey::create('uq')->columns(['a']))
        ;

        $this->assertSame('CREATE TABLE `t` (`a` INT NULL, PRIMARY KEY (`a`), CONSTRAINT `uq` UNIQUE (`a`))', $sql);
    }

    public function testTruncateCarriesRestrict(): void
    {
        $this->assertSame('TRUNCATE TABLE `t` RESTRICT', (string) Table::truncate('t')->restrict());
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame('CREATE TABLE "t" ("a" INT NULL)', Table::create('t')->column(Column::create('a', DataType::Int))->toSql(new PostgresDialect()));
    }

    /**
     * Each protected step of the renderer is reachable from a subclass and renders its own fragment.
     *
     * A dialect extends a renderer by overriding these, so they stay protected; the fragment each
     * one returns is what an override replaces.
     *
     * @param list<mixed> $arguments
     */
    #[DataProvider('fragmentProvider')]
    public function testEachProtectedStepRendersItsFragment(string $method, array $arguments, string $fragment): void
    {
        $renderer = new class(new DefaultDialect()) extends TableRenderer {
            public function call(string $method, mixed ...$arguments): mixed
            {
                return $this->{$method}(...$arguments);
            }
        };

        $this->assertSame($fragment, $renderer->call($method, ...$arguments));
    }

    /** @return array<string, array{string, list<mixed>, string}> */
    public static function fragmentProvider(): array
    {
        $table = Table::create('t')->column(Column::create('a', DataType::Int));

        return [
            'renderCreate' => ['renderCreate', [$table], 'CREATE TABLE `t` (`a` INT NULL)'],
            'renderIndexDefinition' => ['renderIndexDefinition', [$table, Index::create('i')->columns(['a'])->unique()], 'UNIQUE INDEX `i` (`a`)'],
            'renderAlter' => ['renderAlter', [Table::alter('t')->dropColumn('a')], 'ALTER TABLE `t` DROP COLUMN `a`'],
            'renderAlterOperation' => ['renderAlterOperation', [$table, ['type' => 'DROP COLUMN', 'name' => 'a']], 'DROP COLUMN `a`'],
            'renderDrop' => ['renderDrop', [Table::drop('t')->ifExists()], 'DROP TABLE IF EXISTS `t`'],
        ];
    }

    public function testCascadeClearsAnEarlierRestrict(): void
    {
        $component = Table::drop('t')->restrict()->cascade();

        $this->assertSame('DROP TABLE `t` CASCADE', (string) $component);
        $this->assertFalse($component->restrict);
    }

    public function testRestartIdentityClearsAnEarlierContinueIdentity(): void
    {
        $component = Table::truncate('t')->continueIdentity()->restartIdentity();

        $this->assertSame('TRUNCATE TABLE `t` RESTART IDENTITY', (string) $component);
        $this->assertFalse($component->continueIdentity);
    }

    public function testModifyColumnRefusesCreateMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This method is only available in ALTER mode. Use Table::alter().');

        Table::create('t')->modifyColumn(Column::create('a', DataType::Int));
    }

    public function testRenameColumnRefusesCreateMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This method is only available in ALTER mode. Use Table::alter().');

        Table::create('t')->renameColumn('a', 'b');
    }

    public function testRenameToRefusesCreateMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This method is only available in ALTER mode. Use Table::alter().');

        Table::create('t')->renameTo('u');
    }

    public function testDropConstraintRefusesCreateMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This method is only available in ALTER mode. Use Table::alter().');

        Table::create('t')->dropConstraint('c');
    }

    public function testAlterModeQueuesOperationsWithoutTouchingTheDefinition(): void
    {
        $table = Table::alter('t')
            ->column(Column::create('a', DataType::Int))
            ->index(Index::create('i')->columns(['a']))
            ->constraint(UniqueKey::create('uq')->columns(['a']))
        ;

        $this->assertCount(0, $table->columns);
        $this->assertCount(0, $table->indexes);
        $this->assertCount(0, $table->constraints);
        $this->assertCount(3, $table->alterOperations);
    }

    public function testTheConstructorKeepsTheVectorsItIsGiven(): void
    {
        $columns = Vector::of(Column::class);
        $indexes = Vector::of(Index::class);
        $constraints = Vector::of(ExpressionInterface::class);

        $table = new Table('t', $columns, $indexes, $constraints);

        $this->assertSame($columns, $table->columns);
        $this->assertSame($indexes, $table->indexes);
        $this->assertSame($constraints, $table->constraints);
    }

    public function testAnUnknownAlterOperationIsRefusedByName(): void
    {
        $renderer = new class(new DefaultDialect()) extends TableRenderer {
            public function call(string $method, mixed ...$arguments): mixed
            {
                return $this->{$method}(...$arguments);
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported ALTER TABLE operation: BOGUS');

        $renderer->call('renderAlterOperation', Table::alter('t'), ['type' => 'BOGUS']);
    }

    public function testAnUnknownModeIsRefused(): void
    {
        // The mode is set only by the builder's own static constructors, so an unknown one is
        // forced in through reflection: the renderer must still refuse it by name.
        $component = Table::create('t');
        new ReflectionProperty($component, 'mode')->setValue($component, 'BOGUS');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported table mode: BOGUS');

        (string) $component;
    }
}
