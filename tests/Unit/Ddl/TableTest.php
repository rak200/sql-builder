<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Collections\Vector;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\AlterAlgorithm;
use Rak200\SqlBuilder\Ddl\Enum\AlterLock;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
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
        $this->assertSame('ALTER TABLE `t` DROP INDEX `rep.ix`', (string) Table::alter('t')->dropIndex('rep.ix'));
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

    /** The clauses hold for every change of the ALTER TABLE and end it, `ALGORITHM` first, each as it was named last; null takes one off. */
    public function testAnAlterTableEndsWithItsAlgorithmAndItsLock(): void
    {
        $alter = static fn (): Table => Table::alter('t')->addColumn(Column::create('a', DataType::Int))->dropColumn('b');
        $sql = 'ALTER TABLE `t` ADD COLUMN `a` INT NULL, DROP COLUMN `b`';

        $this->assertSame("{$sql}, ALGORITHM=INSTANT, LOCK=NONE", (string) $alter()->lock(AlterLock::None)->algorithm(AlterAlgorithm::Instant));
        $this->assertSame("{$sql}, LOCK=SHARED", (string) $alter()->lock(AlterLock::None)->lock(AlterLock::Shared));
        $this->assertSame("{$sql}, ALGORITHM=COPY", (string) $alter()->algorithm(AlterAlgorithm::Inplace)->algorithm(AlterAlgorithm::Copy));
        $this->assertSame($sql, (string) $alter()->lock(AlterLock::Default)->algorithm(AlterAlgorithm::Default)->lock(null)->algorithm(null));
    }

    /** An index added or dropped concurrently is `LOCK=NONE`, which is written once where `lock()` names it too. */
    public function testAConcurrentIndexSharesTheLockThatNamesTheSame(): void
    {
        $this->assertSame(
            'ALTER TABLE `t` ADD INDEX `i` (`a`), DROP INDEX `j`, ALGORITHM=NOCOPY, LOCK=NONE',
            (string) Table::alter('t')
                ->index(Index::create('i')->columns(['a'])->concurrently())
                ->dropIndex(Index::drop('j')->concurrently())
                ->algorithm(AlterAlgorithm::NoCopy)
                ->lock(AlterLock::None)
        );
    }

    /** @param Closure(): Table $alter */
    #[DataProvider('lockBesideAConcurrentIndexProvider')]
    public function testAConcurrentIndexIsRefusedUnderAnotherLock(Closure $alter, string $lock): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Index ix is concurrently(), which is LOCK=NONE, and lock() names LOCK={$lock} for the same ALTER TABLE; drop one of the two.");

        (string) $alter();
    }

    /**
     * Every lock but `NONE`, `DEFAULT` too, which lets the engine take one.
     *
     * @return iterable<string, array{Closure(): Table, string}>
     */
    public static function lockBesideAConcurrentIndexProvider(): iterable
    {
        foreach ([AlterLock::Default, AlterLock::Shared, AlterLock::Exclusive] as $lock) {
            yield "an index added, {$lock->value}" => [
                static fn (): Table => Table::alter('t')->dropColumn('b')->index(Index::create('ix')->columns(['a'])->concurrently())->lock($lock),
                $lock->value,
            ];

            yield "an index dropped, {$lock->value}" => [static fn (): Table => Table::alter('t')->dropIndex(Index::drop('ix')->concurrently())->lock($lock), $lock->value];
        }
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

    /** `NOT VALID` follows all that the constraint has, on the ones that are, named or not, and on no other. */
    public function testAlterAddsAConstraintNotValid(): void
    {
        $this->assertSame(
            'ALTER TABLE `t` ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `r` (`id`) ON DELETE CASCADE NOT VALID, '
            . 'ADD CHECK (a > 0) NOT VALID, ADD CONSTRAINT `ck` CHECK (b > 0), ADD CONSTRAINT `uq` UNIQUE (`a`)',
            (string) Table::alter('t')
                ->constraint(ForeignKey::create('fk')->columns(['a'])->references('r', ['id'])->onDelete(ForeignKeyAction::CASCADE)->notValid())
                ->constraint(Check::create()->condition('a > 0')->notValid())
                ->constraint(Check::create('ck')->condition('b > 0')->notValid()->notValid(false))
                ->constraint(UniqueKey::create('uq')->columns(['a']))
        );
    }

    /** A new table holds no row to check, so it takes the constraint as any other, on the dialects that refuse it in ALTER TABLE too. */
    #[DataProvider('dialectProvider')]
    public function testCreateIgnoresThatAConstraintIsNotValid(Dialect $dialect): void
    {
        $table = static fn (bool $notValid): string => Table::create('t')
            ->column(Column::create('a', DataType::Int))
            ->constraint(ForeignKey::create('fk')->columns(['a'])->references('r', ['id'])->notValid($notValid))
            ->constraint(Check::create('ck')->condition('a > 0')->notValid($notValid))
            ->toSql($dialect)
        ;

        $this->assertStringNotContainsString('VALID', $table(true));
        $this->assertSame($table(false), $table(true));
    }

    /** @return array<string, array{Dialect}> */
    public static function dialectProvider(): array
    {
        return [
            'the default' => [new DefaultDialect()],
            'MariaDB' => [new MariaDbDialect('11.8')],
            'PostgreSQL' => [new PostgresDialect('17')],
            'SQLite' => [new SqliteDialect()],
        ];
    }

    public function testAlterValidatesAConstraint(): void
    {
        $this->assertSame('ALTER TABLE `t` VALIDATE CONSTRAINT `fk`, VALIDATE CONSTRAINT `ck`', (string) Table::alter('t')->validateConstraint('fk')->validateConstraint('ck'));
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
            'renderChanges' => ['renderChanges', [Table::alter('t')->lock(AlterLock::None), ['DROP COLUMN `a`', 'DROP COLUMN `b`']], 'ALTER TABLE `t` DROP COLUMN `a`, DROP COLUMN `b`, LOCK=NONE'],
            'renderAlterOperation' => ['renderAlterOperation', [$table, ['type' => 'DROP COLUMN', 'name' => 'a']], 'DROP COLUMN `a`'],
            'renderDrop' => ['renderDrop', [Table::drop('t')->ifExists()], 'DROP TABLE IF EXISTS `t`'],
            'renderComment' => ['renderComment', [$table, "It's"], "COMMENT 'It''s'"],
            'renderIndexDrop' => ['renderIndexDrop', [$table, 'i', Index::drop('i')->ifExists()], 'DROP INDEX IF EXISTS `i`'],
        ];
    }

    /**
     * The six steps toStatements() splits a table by are reachable from a subclass, and the
     * default renderer answers each with the table whole, a change beside its rename included, and
     * its operations in the order they were queued in.
     *
     * PostgreSQL's, SQLite's and MariaDB's renderers override them, so they stay protected.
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
        $this->assertFalse($renderer->call('apartFrom', [['type' => 'RENAME COLUMN', 'old' => 'a', 'new' => 'b']], ['type' => 'MODIFY COLUMN', 'column' => Column::create('b', DataType::Int)]));
        $table = Table::alter('t')->renameTo('u')->dropColumn('a');
        $this->assertSame($table->alterOperations, $renderer->call('inOrder', $table));
        $this->assertSame(['ALTER TABLE `t` RENAME TO `u`, DROP COLUMN `a`'], $renderer->call('renderAlterTables', $table));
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
     * A statement split off holds each operation as it was given, what a change and a comment were
     * and a dropped column's definition included, so that a renderer reads the same operation in
     * a statement of its own as beside others.
     */
    public function testAStatementSplitOffHoldsEachOperationAsItWasGiven(): void
    {
        $renderer = new class(new DefaultDialect()) extends TableRenderer {
            protected function standsAlone(array $operation): bool
            {
                return true;
            }

            protected function renderAlterOperation(Table $table, array $operation): string
            {
                return parent::renderAlterOperation($table, $operation) . ' -- ' . implode(', ', array_keys($operation));
            }
        };

        $this->assertSame(
            [
                "ALTER TABLE `t` COMMENT 'New' -- type, comment, from",
                'ALTER TABLE `t` MODIFY COLUMN `a` BIGINT NULL -- type, column, from',
                'ALTER TABLE `t` DROP COLUMN `b` -- type, name, column',
            ],
            $renderer->renderStatements(Table::alter('t')
                ->comment('New', 'Old')
                ->modifyColumn(Column::create('a', DataType::BigInt), Column::create('a', DataType::Int))
                ->dropColumn(Column::create('b', DataType::Int)))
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
        $this->assertSame(
            ['ALTER TABLE `rep`.`t.1` RENAME TO `t.2`', 'ALTER TABLE `rep`.`t.2` DROP COLUMN `a`'],
            $renderer->renderStatements(Table::alter('rep.t\.1')->renameTo('t\.2')->dropColumn('a'))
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

    public function testValidateConstraintRefusesCreateMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This method is only available in ALTER mode. Use Table::alter().');

        Table::create('t')->validateConstraint('fk');
    }

    public function testLockRefusesCreateMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This method is only available in ALTER mode. Use Table::alter().');

        Table::create('t')->lock(AlterLock::None);
    }

    public function testAlgorithmRefusesCreateMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This method is only available in ALTER mode. Use Table::alter().');

        Table::create('t')->algorithm(AlterAlgorithm::Instant);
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

    public function testDropColumnTakesTheColumnsDefinitionAndDropsItByName(): void
    {
        $column = Column::create('a', DataType::Int);
        $table = Table::alter('t')->dropColumn($column);

        $this->assertSame('ALTER TABLE `t` DROP COLUMN `a`', (string) $table);
        $this->assertSame([['type' => 'DROP COLUMN', 'name' => 'a', 'column' => $column]], $table->alterOperations);
        $this->assertSame([['type' => 'DROP COLUMN', 'name' => 'a']], Table::alter('t')->dropColumn('a')->alterOperations);
    }

    public function testDropConstraintTakesTheConstraintsDefinitionAndDropsItByName(): void
    {
        $key = UniqueKey::create('uq')->columns(['a']);
        $table = Table::alter('t')->dropConstraint($key);

        $this->assertSame('ALTER TABLE `t` DROP CONSTRAINT `uq`', (string) $table);
        $this->assertSame([['type' => 'DROP CONSTRAINT', 'name' => 'uq', 'constraint' => $key]], $table->alterOperations);
        $this->assertSame([['type' => 'DROP CONSTRAINT', 'name' => 'uq']], Table::alter('t')->dropConstraint('uq')->alterOperations);
    }

    public function testDropConstraintRefusesAConstraintWithNoName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('dropConstraint() drops a constraint by its name, and the one given has none.');

        Table::alter('t')->dropConstraint(UniqueKey::create()->columns(['a']));
    }

    public function testDropIndexDropsTheIndexAmongTheOperations(): void
    {
        $index = Index::create('ix')->table('t')->columns(['a']);
        $table = Table::alter('t')->dropIndex($index)->addColumn(Column::create('b', DataType::Int));

        $this->assertSame('ALTER TABLE `t` DROP INDEX `ix`, ADD COLUMN `b` INT NULL', (string) $table);
        $this->assertSame(['type' => 'DROP INDEX', 'name' => 'ix', 'index' => $index], $table->alterOperations[0]);
        $this->assertSame([['type' => 'DROP INDEX', 'name' => 'ix']], Table::alter('t')->dropIndex('ix')->alterOperations);
        $this->assertSame('ALTER TABLE `t` DROP INDEX IF EXISTS `ix`', (string) Table::alter('t')->dropIndex(Index::drop('ix')->ifExists()));
    }

    public function testAnIndexDroppedConcurrentlyMakesTheAlterTableLockNothing(): void
    {
        $this->assertSame('ALTER TABLE `t` DROP INDEX `ix`, LOCK=NONE', (string) Table::alter('t')->dropIndex(Index::drop('ix')->concurrently()));
        $this->assertSame('ALTER TABLE `t` DROP INDEX `ix`', (string) Table::alter('t')->dropIndex('ix'));
    }

    public function testDropIndexRefusesAnIndexOfAnotherTable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Index ix belongs to table u, not to t.');

        (string) Table::alter('t')->dropIndex(Index::drop('ix')->table('u'));
    }

    public function testDropIndexAmongTheOperationsTakesNoCascade(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('DROP INDEX inside ALTER TABLE takes no CASCADE, so ix cannot drop with one.');

        (string) Table::alter('t')->dropIndex(Index::drop('ix')->cascade());
    }

    public function testDropIndexRefusesCreateMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This method is only available in ALTER mode. Use Table::alter().');

        Table::create('t')->dropIndex('ix');
    }

    /**
     * A renderer that gives every operation a statement of its own queues each drop with what it was
     * given: the definition, where it was given one.
     */
    public function testASplitKeepsEachOperationWhole(): void
    {
        $renderer = new class(new DefaultDialect()) extends TableRenderer {
            /** @var list<array<string, mixed>> */
            public array $seen = [];

            protected function standsAlone(array $operation): bool
            {
                return true;
            }

            protected function renderAlterOperation(Table $table, array $operation): string
            {
                $this->seen[] = $operation;

                return parent::renderAlterOperation($table, $operation);
            }
        };
        $table = Table::alter('t')
            ->dropColumn(Column::create('a', DataType::Int))
            ->dropConstraint(UniqueKey::create('uq')->columns(['b']))
            ->dropIndex(Index::create('ix')->columns(['c']))
            ->dropColumn('d')
        ;

        $this->assertCount(4, $renderer->renderStatements($table));
        $this->assertSame($table->alterOperations, $renderer->seen);
    }

    public function testACreateReversesToADrop(): void
    {
        $table = Table::create('t')->column(Column::create('a', DataType::Int))->index(Index::create('i')->columns(['a']));

        $this->assertSame('DROP TABLE `t`', (string) $table->reverse());
        $this->assertSame('DROP TABLE IF EXISTS `t`', (string) Table::create('t')->column(Column::create('a', DataType::Int))->ifNotExists()->reverse());
        $this->assertSame('CREATE TABLE `t` (`a` INT NULL, INDEX `i` (`a`))', (string) $table);
    }

    public function testADropCannotBeReversed(): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('DROP TABLE holds no definition of t, so it cannot be reversed.');

        Table::drop('t')->reverse();
    }

    public function testATruncateCannotBeReversed(): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('TRUNCATE TABLE holds none of the rows it removes from t, so it cannot be reversed.');

        Table::truncate('t')->reverse();
    }

    /**
     * An ALTER TABLE reverses to one that undoes each operation, the last first, on the table by the
     * name its rename leaves it with; reversed again, it is the ALTER TABLE it was.
     */
    public function testAnAlterReversesEachOperationTheLastFirst(): void
    {
        $table = Table::alter('t')
            ->addColumn(Column::create('plan', DataType::VarChar)->length(10))
            ->index(Index::create('ix')->columns(['plan'])->ifNotExists())
            ->constraint(UniqueKey::create('uq')->columns(['plan']))
            ->dropColumn(Column::create('legacy', DataType::Int))
            ->dropIndex(Index::create('ix_old')->columns(['legacy']))
            ->dropConstraint(UniqueKey::create('uq_old')->columns(['legacy']))
            ->renameColumn('mail', 'email')
            ->renameTo('u')
        ;
        $sql = (string) $table;

        $this->assertSame(
            'ALTER TABLE `u` RENAME TO `t`, RENAME COLUMN `email` TO `mail`, ADD CONSTRAINT `uq_old` UNIQUE (`legacy`), '
            . 'ADD INDEX `ix_old` (`legacy`), ADD COLUMN `legacy` INT NULL, DROP CONSTRAINT `uq`, DROP INDEX IF EXISTS `ix`, '
            . 'DROP COLUMN `plan`',
            (string) $table->reverse()
        );
        $this->assertSame($sql, (string) $table->reverse()->reverse());
        $this->assertSame($sql, (string) $table);
    }

    /** The reverse holds copies of the definitions, so a change to one leaves the other statement alone. */
    public function testTheReverseHoldsCopiesOfTheDefinitions(): void
    {
        $table = Table::alter('t')
            ->addColumn(Column::create('a', DataType::Int))
            ->dropColumn(Column::create('b', DataType::Int))
            ->constraint(UniqueKey::create('uq')->columns(['a']))
            ->dropConstraint(UniqueKey::create('uq_b')->columns(['b']))
            ->index(Index::create('ix')->columns(['a']))
            ->dropIndex(Index::create('ix_b')->columns(['b']))
        ;
        $definitions = static fn (Table $table): array => array_values(array_filter(
            array_map(static fn (array $operation): ?object => $operation['column'] ?? $operation['constraint'] ?? $operation['index'] ?? null, $table->alterOperations)
        ));
        $original = $definitions($table);
        $reversed = $definitions($table->reverse());

        $this->assertCount(6, $reversed);
        foreach ($reversed as $definition) {
            $this->assertNotContains($definition, $original);
        }
    }

    /**
     * An index that names its table names it, in the reverse, by the name this ALTER TABLE leaves it
     * with, which is where the reverse starts; an index that names none stays without one.
     */
    public function testAnIndexInTheReverseNamesTheTableAsTheReverseDoes(): void
    {
        $index = Index::create('ix')->table('rep.t')->columns(['a']);
        $table = Table::alter('rep.t')->index($index)->dropIndex(Index::create('iy')->columns(['b']))->renameTo('u');
        $reversed = $table->reverse();
        $indexOf = static function (Table $table, int $at): Index {
            $index = $table->alterOperations[$at]['index'] ?? null;
            self::assertInstanceOf(Index::class, $index);

            return $index;
        };

        $this->assertSame('ALTER TABLE `rep`.`u` RENAME TO `t`, ADD INDEX `iy` (`b`), DROP INDEX `ix`', (string) $reversed);
        $this->assertSame(['rep.u', ''], [$indexOf($reversed, 2)->table, $indexOf($reversed, 1)->table]);
        $this->assertSame('rep.t', $indexOf($reversed->reverse(), 0)->table);
        $this->assertSame((string) $table, (string) $reversed->reverse());
        $this->assertSame('rep.t', $index->table);
    }

    /**
     * A change given what it was reverses to the change back, which holds what it undoes, so that
     * reversed again it is the change it was: a column's definition, and the table's comment.
     */
    public function testAChangeGivenWhatItWasReversesToTheChangeBack(): void
    {
        $table = Table::alter('t')
            ->modifyColumn(Column::create('a', DataType::BigInt)->nullable(false), Column::create('a', DataType::Int))
            ->comment('Sales', 'Orders')
            ->renameTo('u')
        ;
        $sql = (string) $table;

        $this->assertSame("ALTER TABLE `u` RENAME TO `t`, COMMENT 'Orders', MODIFY COLUMN `a` INT NULL", (string) $table->reverse());
        $this->assertSame($sql, (string) $table->reverse()->reverse());
    }

    /**
     * A constraint added `NOT VALID` reverses to its drop, and one dropped is added back as the
     * definition given says. A validation reverses to itself, which does nothing to a valid
     * constraint, as nothing takes one back: a reverse written as the validation's own would refuse
     * the whole ALTER TABLE.
     */
    public function testAConstraintAddedNotValidAndValidatedReverses(): void
    {
        $table = Table::alter('t')
            ->constraint(Check::create('ck')->condition('a > 0')->notValid())
            ->dropConstraint(Check::create('ck_old')->condition('a > 1')->notValid())
            ->validateConstraint('fk')
            ->renameTo('u')
        ;
        $sql = (string) $table;

        $this->assertSame(
            'ALTER TABLE `u` RENAME TO `t`, VALIDATE CONSTRAINT `fk`, ADD CONSTRAINT `ck_old` CHECK (a > 1) NOT VALID, DROP CONSTRAINT `ck`',
            (string) $table->reverse()
        );
        $this->assertSame($sql, (string) $table->reverse()->reverse());
    }

    /**
     * The reverse keeps the clauses, so that undoing a change is held to what making it was: an engine
     * that would lock or copy the table for it refuses. A clause given to the reverse replaces its own,
     * and leaves the one it reverses as it was.
     */
    public function testTheReverseKeepsTheLockAndTheAlgorithm(): void
    {
        $table = Table::alter('t')->addColumn(Column::create('a', DataType::Int))->lock(AlterLock::None)->algorithm(AlterAlgorithm::Instant);
        $sql = 'ALTER TABLE `t` ADD COLUMN `a` INT NULL, ALGORITHM=INSTANT, LOCK=NONE';

        $this->assertSame('ALTER TABLE `t` DROP COLUMN `a`, ALGORITHM=INSTANT, LOCK=NONE', (string) $table->reverse());
        $this->assertSame($sql, (string) $table->reverse()->reverse());
        $this->assertSame('ALTER TABLE `t` DROP COLUMN `a`, LOCK=SHARED', (string) $table->reverse()->lock(AlterLock::Shared)->algorithm(null));
        $this->assertSame($sql, (string) $table);
    }

    /** The reverse of a change holds copies of both definitions, so a change to either leaves it alone. */
    public function testTheReverseOfAChangeHoldsCopiesOfBothDefinitions(): void
    {
        $to = Column::create('a', DataType::BigInt);
        $from = Column::create('a', DataType::Int);
        $operation = Table::alter('t')->modifyColumn($to, $from)->reverse()->alterOperations[0];

        $this->assertSame('MODIFY COLUMN', $operation['type']);
        $this->assertEquals([$from, $to], [$operation['column'] ?? null, $operation['from'] ?? null]);
        $this->assertNotSame($from, $operation['column'] ?? null);
        $this->assertNotSame($to, $operation['from'] ?? null);
    }

    /** A change is to a column by its name, so what it was is a definition by the same name. */
    public function testAChangeIsGivenWhatTheColumnWasUnderItsName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('modifyColumn() changes a by its name, and the definition it had is named b.');

        Table::alter('t')->modifyColumn(Column::create('a', DataType::Int), Column::create('b', DataType::Int));
    }

    /** A table is renamed back to the name it had: with its schema where the rename gave one, and without where it did not. */
    public function testARenameReversesToTheNameTheTableHad(): void
    {
        $this->assertSame('ALTER TABLE `u` RENAME TO `t`', (string) Table::alter('t')->renameTo('u')->reverse());
        $this->assertSame('ALTER TABLE `rep`.`u` RENAME TO `t`', (string) Table::alter('rep.t')->renameTo('u')->reverse());
        $this->assertSame('ALTER TABLE `arch`.`u` RENAME TO `rep`.`t`', (string) Table::alter('rep.t')->renameTo('arch.u')->reverse());
        $this->assertSame('ALTER TABLE `rep`.`v` RENAME TO `u`, RENAME TO `t`', (string) Table::alter('rep.t')->renameTo('u')->renameTo('v')->reverse());
        $this->assertSame('ALTER TABLE `rep`.`t.2` RENAME TO `t.1`', (string) Table::alter('rep.t\.1')->renameTo('t\.2')->reverse());
        $this->assertSame('ALTER TABLE `arch`.`t.2` RENAME TO `rep`.`t.1`', (string) Table::alter('rep.t\.1')->renameTo('arch.t\.2')->reverse());
    }

    /**
     * @param Closure(): Table $table
     */
    #[DataProvider('irreversibleProvider')]
    public function testAnAlterThatDoesNotHoldWhatUndoingItTakesCannotBeReversed(Closure $table, string $message): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage($message);

        $table()->reverse();
    }

    /** @return array<string, array{Closure(): Table, string}> */
    public static function irreversibleProvider(): array
    {
        return [
            'a modified column' => [
                static fn (): Table => Table::alter('t')->modifyColumn(Column::create('a', DataType::BigInt)),
                'modifyColumn() holds a as it will be, not as it was, so it cannot be reversed; give it the Column it was, as from.',
            ],
            'a changed comment, after a rename' => [
                static fn (): Table => Table::alter('t')->renameTo('u')->comment('x'),
                'comment() holds the comment of u as it will be, not as it was, so it cannot be reversed; give it the comment it was, as from.',
            ],
            'a column dropped by name' => [
                static fn (): Table => Table::alter('t')->addColumn(Column::create('b', DataType::Int))->dropColumn('a'),
                'dropColumn() holds no definition of a to add it back; give it the Column.',
            ],
            'an index dropped by name' => [
                static fn (): Table => Table::alter('t')->dropIndex('ix'),
                'dropIndex() holds no definition of ix to create it again; give it the Index, from Index::create().',
            ],
            'an index dropped as Index::drop() gives it' => [
                static fn (): Table => Table::alter('t')->dropIndex(Index::drop('ix')->ifExists()),
                'dropIndex() holds no definition of ix to create it again; give it the Index, from Index::create().',
            ],
            'a constraint dropped by name' => [
                static fn (): Table => Table::alter('t')->dropConstraint('uq'),
                'dropConstraint() holds no definition of uq to add it back; give it the constraint.',
            ],
            'a constraint added with no name' => [
                static fn (): Table => Table::alter('t')->constraint(UniqueKey::create()->columns(['a'])),
                'A constraint added to t with no name cannot be dropped by one; name it.',
            ],
            'a constraint added as an expression' => [
                static fn (): Table => Table::alter('t')->constraint(Expr::raw('CHECK (a > 0)')),
                'A constraint added to t with no name cannot be dropped by one; name it.',
            ],
        ];
    }
}
