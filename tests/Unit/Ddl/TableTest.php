<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use Closure;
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

    public function testIfNotExistsGuardsCreateTable(): void
    {
        $table = static fn (): Table => Table::create('t')->column(Column::create('a', DataType::Int));

        $this->assertSame('CREATE TABLE IF NOT EXISTS `t` (`a` INT NULL)', (string) $table()->ifNotExists());
        $this->assertSame('CREATE TABLE `t` (`a` INT NULL)', (string) $table()->ifNotExists()->ifNotExists(false));
    }

    public function testATableHasNoCommentUntilItIsGivenOne(): void
    {
        $this->assertNull(Table::create('t')->comment);
    }

    /** The comment follows the definitions, and a quote and a backslash in it are escaped as any string is. */
    public function testACommentFollowsTheDefinitions(): void
    {
        $this->assertSame(
            "CREATE TABLE `t` (`a` INT NULL COMMENT 'b', UNIQUE INDEX `i` (`a`)) COMMENT 'People''s \\\\ table'",
            (string) Table::create('t')
                ->comment("People's \\ table")
                ->column(Column::create('a', DataType::Int)->comment('b'))
                ->index(Index::create('i')->columns(['a'])->unique())
        );
    }

    /** In ALTER mode a comment is an operation, in its place among the others, and the table holds none. */
    public function testACommentInAlterModeQueuesAChangeToIt(): void
    {
        $table = Table::alter('t')->addColumn(Column::create('b', DataType::Int))->comment('x')->dropColumn('c');

        $this->assertSame("ALTER TABLE `t` ADD COLUMN `b` INT NULL, COMMENT 'x', DROP COLUMN `c`", (string) $table);
        $this->assertSame(['type' => 'COMMENT', 'comment' => 'x'], $table->alterOperations[1]);
        $this->assertNull($table->comment);
        $this->assertSame("ALTER TABLE `t` COMMENT ''", (string) Table::alter('t')->comment(''));
    }

    public function testTheOtherStatementsIgnoreAComment(): void
    {
        $this->assertSame('DROP TABLE `t`', (string) Table::drop('t')->comment('x'));
        $this->assertSame('TRUNCATE TABLE `t`', (string) Table::truncate('t')->comment('x'));
    }

    public function testTheConstructorTakesAComment(): void
    {
        $this->assertSame("CREATE TABLE `t` (`a` INT NULL) COMMENT 'x'", (string) new Table('t', Vector::of(Column::class, [Column::create('a', DataType::Int)]), null, null, 'x'));
    }

    public function testTheOtherStatementsIgnoreIfNotExists(): void
    {
        $this->assertSame('ALTER TABLE `t` DROP COLUMN `a`', (string) Table::alter('t')->dropColumn('a')->ifNotExists());
        $this->assertSame('DROP TABLE `t`', (string) Table::drop('t')->ifNotExists());
        $this->assertSame('TRUNCATE TABLE `t`', (string) Table::truncate('t')->ifNotExists());
    }

    /**
     * An ALTER TABLE that adds an index concurrently ends with `LOCK=NONE`, MariaDB's form, which holds
     * for the whole statement; one that adds none concurrently writes nothing, and nor does CREATE
     * TABLE, where an index is as new as its table.
     */
    public function testAnIndexAddedConcurrentlyMakesTheAlterTableLockNothing(): void
    {
        $index = static fn (string $name): Index => Index::create($name)->columns(['a']);

        $this->assertSame(
            'ALTER TABLE `t` ADD COLUMN `a` INT NULL, ADD INDEX `i` (`a`), ADD INDEX `j` (`a`), LOCK=NONE',
            (string) Table::alter('t')->addColumn(Column::create('a', DataType::Int))->index($index('i'))->index($index('j')->concurrently())
        );
        $this->assertSame('ALTER TABLE `t` ADD INDEX `i` (`a`)', (string) Table::alter('t')->index($index('i')->concurrently()->concurrently(false)));
        $this->assertSame(
            'CREATE TABLE `t` (`a` INT NULL, INDEX `i` (`a`))',
            (string) Table::create('t')->column(Column::create('a', DataType::Int))->index($index('i')->concurrently())
        );
    }

    /** MariaDB 10.4 to 13.1 reject `INDEX IF NOT EXISTS` inside CREATE TABLE, and take it in ALTER TABLE ... ADD. */
    public function testAnIndexWritesItsGuardInAlterTableAlone(): void
    {
        $index = static fn (string $name): Index => Index::create($name)->columns(['a'])->ifNotExists();

        $this->assertSame(
            'CREATE TABLE IF NOT EXISTS `t` (`a` INT NULL, INDEX `i` (`a`))',
            (string) Table::create('t')->column(Column::create('a', DataType::Int))->index($index('i'))->ifNotExists()
        );
        $this->assertSame(
            'ALTER TABLE `t` ADD INDEX IF NOT EXISTS `i` (`a`), ADD UNIQUE INDEX IF NOT EXISTS `u` (`a`), ADD INDEX `j` (`a`)',
            (string) Table::alter('t')->index($index('i'))->index($index('u')->unique())->index(Index::create('j')->columns(['a']))
        );
    }

    /**
     * The default dialect, as MariaDB's, takes a table's indexes inside it and every ALTER TABLE
     * operation beside any other, so a table is the one statement it renders as.
     *
     * @param Closure(): Table $table
     */
    #[DataProvider('wholeTableProvider')]
    public function testATableIsOneStatementWhereTheDialectTakesItWhole(Closure $table): void
    {
        $this->assertSame([$table()->toSql(new DefaultDialect())], $table()->toStatements(new DefaultDialect()));
    }

    /** @return array<string, array{Closure(): Table}> */
    public static function wholeTableProvider(): array
    {
        return [
            'CREATE, with indexes' => [static fn (): Table => Table::create('t')
                ->column(Column::create('a', DataType::Int))
                ->index(Index::create('i')->columns(['a']))
                ->index(Index::create('u')->columns(['a'])->unique())
                ->ifNotExists()],
            'CREATE, with comments' => [static fn (): Table => Table::create('t')
                ->column(Column::create('a', DataType::Int)->comment('a'))
                ->comment('t')],
            'ALTER, with every operation' => [static fn (): Table => Table::alter('t')
                ->addColumn(Column::create('b', DataType::Int)->comment('b'))
                ->comment('t')
                ->modifyColumn(Column::create('a', DataType::BigInt)->comment('a'))
                ->index(Index::create('i')->columns(['a']))
                ->constraint(UniqueKey::create('uq')->columns(['a']))
                ->dropColumn('c')
                ->dropConstraint('ck')
                ->renameColumn('b', 'd')
                ->renameTo('u')],
            'DROP' => [static fn (): Table => Table::drop('t')->ifExists()],
            'TRUNCATE' => [static fn (): Table => Table::truncate('t')],
        ];
    }

    public function testStatementsOfAnAlterWithoutOperationsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No ALTER TABLE operations defined.');

        Table::alter('t')->toStatements(new DefaultDialect());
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
            'renderComment' => ['renderComment', [$table, "It's"], "COMMENT 'It''s'"],
        ];
    }

    /**
     * The three steps toStatements() splits a table by are reachable from a subclass, and the
     * default renderer answers each with the table whole.
     *
     * PostgreSQL's and SQLite's renderers override them, so they stay protected.
     */
    public function testEachProtectedSplitStepKeepsTheTableWholeByDefault(): void
    {
        $renderer = new class(new DefaultDialect()) extends TableRenderer {
            public function call(string $method, mixed ...$arguments): mixed
            {
                return $this->{$method}(...$arguments);
            }
        };

        $this->assertFalse($renderer->call('indexesApart'));
        $this->assertFalse($renderer->call('commentsApart'));
        $this->assertFalse($renderer->call('standsAlone', ['type' => 'RENAME TO', 'name' => 'u']));
    }

    /**
     * A renderer that keeps comments apart, and indexes inside the table, gives a new table its
     * indexes in CREATE TABLE and its comments after it: the table's, then each column's that has one,
     * in their order.
     */
    public function testARendererThatKeepsCommentsApartGivesEachAStatementAfterTheTable(): void
    {
        $renderer = new class(new DefaultDialect()) extends TableRenderer {
            protected function commentsApart(): bool
            {
                return true;
            }
        };

        $this->assertSame(
            [
                'CREATE TABLE IF NOT EXISTS `rep`.`t` (`a` INT NULL, `b` INT NULL, `c` INT NULL, INDEX `i` (`a`))',
                "COMMENT ON TABLE `rep`.`t` IS 'T'",
                "COMMENT ON COLUMN `rep`.`t`.`a` IS 'A'",
                "COMMENT ON COLUMN `rep`.`t`.`c` IS ''",
            ],
            $renderer->renderStatements(Table::create('rep.t')
                ->column(Column::create('a', DataType::Int)->comment('A'))
                ->column(Column::create('b', DataType::Int))
                ->column(Column::create('c', DataType::Int)->comment(''))
                ->index(Index::create('i')->columns(['a']))
                ->comment('T')
                ->ifNotExists())
        );
        $this->assertSame(
            ['CREATE TABLE `t` (`a` INT NULL)', "COMMENT ON COLUMN `t`.`a` IS 'A'"],
            $renderer->renderStatements(Table::create('t')->column(Column::create('a', DataType::Int)->comment('A')))
        );
    }

    /**
     * A renderer that gives every operation a statement of its own queues a change to the table's
     * comment as the operation it is.
     */
    public function testACommentStandsAloneAsAnyOperation(): void
    {
        $renderer = new class(new DefaultDialect()) extends TableRenderer {
            protected function standsAlone(array $operation): bool
            {
                return true;
            }
        };

        $this->assertSame(
            ["ALTER TABLE `t` COMMENT 'x'", 'ALTER TABLE `t` DROP COLUMN `a`'],
            $renderer->renderStatements(Table::alter('t')->comment('x')->dropColumn('a'))
        );
    }

    /**
     * A renderer that gives every operation a statement of its own names the table, after a rename,
     * by the new name: in the schema the table was in, unless the new name names one of its own.
     */
    public function testAStatementAfterARenameNamesTheTableByItsNewName(): void
    {
        $renderer = new class(new DefaultDialect()) extends TableRenderer {
            protected function standsAlone(array $operation): bool
            {
                return true;
            }
        };

        $this->assertSame(
            ['ALTER TABLE `rep`.`t` RENAME TO `u`', 'ALTER TABLE `rep`.`u` DROP COLUMN `a`'],
            $renderer->renderStatements(Table::alter('rep.t')->renameTo('u')->dropColumn('a'))
        );
        $this->assertSame(
            ['ALTER TABLE `rep`.`t` RENAME TO `arch`.`u`', 'ALTER TABLE `arch`.`u` DROP COLUMN `a`'],
            $renderer->renderStatements(Table::alter('rep.t')->renameTo('arch.u')->dropColumn('a'))
        );
        $this->assertSame(
            ['ALTER TABLE `t` RENAME TO `u`', 'ALTER TABLE `u` DROP COLUMN `a`'],
            $renderer->renderStatements(Table::alter('t')->renameTo('u')->dropColumn('a'))
        );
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
