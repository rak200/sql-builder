<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Name;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SchemaRenderer;
use ReflectionProperty;

/**
 * @internal
 */
#[CoversClass(Schema::class)]
#[CoversClass(SchemaRenderer::class)]
final class SchemaTest extends TestCase
{
    public function testCreateEmitsCreateSchema(): void
    {
        $this->assertSame('CREATE SCHEMA `reporting`', (string) Schema::create('reporting'));
    }

    public function testCreateWithIfNotExists(): void
    {
        $this->assertSame(
            'CREATE SCHEMA IF NOT EXISTS `reporting`',
            (string) Schema::create('reporting')->ifNotExists()
        );
    }

    public function testCreateWithAuthorization(): void
    {
        $this->assertSame(
            'CREATE SCHEMA `reporting` AUTHORIZATION `analytics`',
            (string) Schema::create('reporting')->authorization('analytics')
        );
    }

    public function testCreateWithIfNotExistsAndAuthorization(): void
    {
        $this->assertSame(
            'CREATE SCHEMA IF NOT EXISTS `reporting` AUTHORIZATION `analytics`',
            (string) Schema::create('reporting')->ifNotExists()->authorization('analytics')
        );
    }

    public function testDropEmitsDropSchema(): void
    {
        $this->assertSame('DROP SCHEMA `legacy`', (string) Schema::drop('legacy'));
    }

    public function testDropWithIfExistsCascade(): void
    {
        $this->assertSame(
            'DROP SCHEMA IF EXISTS `legacy` CASCADE',
            (string) Schema::drop('legacy')->ifExists()->cascade()
        );
    }

    public function testDropWithRestrict(): void
    {
        $this->assertSame(
            'DROP SCHEMA `legacy` RESTRICT',
            (string) Schema::drop('legacy')->restrict()
        );
    }

    public function testCascadeAndRestrictAreMutuallyExclusive(): void
    {
        $schema = Schema::drop('legacy')->cascade()->restrict();
        $this->assertSame('DROP SCHEMA `legacy` RESTRICT', (string) $schema);

        $schema = Schema::drop('legacy')->restrict()->cascade();
        $this->assertSame('DROP SCHEMA `legacy` CASCADE', (string) $schema);
    }

    public function testAlterRenamesSchema(): void
    {
        $this->assertSame(
            'ALTER SCHEMA `old_name` RENAME TO `new_name`',
            (string) Schema::alter('old_name')->renameTo('new_name')
        );
    }

    public function testAlterWithoutRenameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) Schema::alter('x');
    }

    public function testRenameToOutsideAlterModeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Schema::create('x')->renameTo('y');
    }

    public function testNameSetterChangesName(): void
    {
        $schema = Schema::create('first')->name('second');
        $this->assertSame('CREATE SCHEMA `second`', (string) $schema);
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame('CREATE SCHEMA "app"', Schema::create('app')->toSql(new PostgresDialect()));
    }

    public function testCascadeClearsAnEarlierRestrict(): void
    {
        $component = Schema::drop('app')->restrict()->cascade();

        $this->assertSame('DROP SCHEMA `app` CASCADE', (string) $component);
        $this->assertFalse($component->restrict);
    }

    public function testAnUnknownModeIsRefused(): void
    {
        // The mode is set only by the builder's own static constructors, so an unknown one is
        // forced in through reflection: the renderer must still refuse it by name.
        $component = Schema::create('app');
        new ReflectionProperty($component, 'mode')->setValue($component, 'BOGUS');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported schema operation: BOGUS');

        (string) $component;
    }

    public function testACreateReversesToADrop(): void
    {
        $schema = Schema::create('s')->authorization('owner');

        $this->assertSame('DROP SCHEMA "s"', $schema->reverse()->toSql(new PostgresDialect()));
        $this->assertSame('DROP SCHEMA IF EXISTS "s"', Schema::create('s')->ifNotExists()->reverse()->toSql(new PostgresDialect()));
        $this->assertSame(Schema::MODE_CREATE, $schema->mode);
    }

    public function testARenameReversesToTheRenameBack(): void
    {
        $this->assertSame('ALTER SCHEMA "r" RENAME TO "s"', Schema::alter('s')->renameTo('r')->reverse()->toSql(new PostgresDialect()));
    }

    /** The reverse of an ALTER SCHEMA with nothing to do has nothing to do, and renders as the ALTER does. */
    public function testAnAlterWithNoRenameReversesToOneWithNone(): void
    {
        $reversed = Schema::alter('s')->reverse();

        $this->assertSame([Schema::MODE_ALTER, 's', null], [$reversed->mode, $reversed->name, $reversed->renameTo]);
    }

    public function testADropCannotBeReversed(): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('DROP SCHEMA holds no definition of s, so it cannot be reversed.');

        Schema::drop('s')->reverse();
    }

    /**
     * The diff of two definitions is the ALTER TABLE that turns the first into the second, and its
     * reverse turns it back; reversed twice, it is the diff again.
     *
     * @param Closure(): Table          $before
     * @param Closure(): Table          $after
     * @param array<int|string, string> $renames
     */
    #[DataProvider('diffProvider')]
    public function testADiffChangesWhatDiffersAndItsReverseChangesItBack(Closure $before, Closure $after, array $renames, string $up, string $down): void
    {
        $diff = Schema::diff($before(), $after(), $renames);

        $this->assertSame([Table::MODE_ALTER, $before()->name], [$diff->mode, $diff->name]);
        $this->assertSame($up, (string) $diff);
        $this->assertSame($down, (string) $diff->reverse());
        $this->assertSame($up, (string) $diff->reverse()->reverse());
    }

    /** @return array<string, array{Closure(): Table, Closure(): Table, array<int|string, string>, string, string}> */
    public static function diffProvider(): array
    {
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $t = static fn (Column ...$columns): Table => Table::create('t')->columns(...$columns);
        $key = static fn (string $column): ForeignKey => ForeignKey::create('fk')->columns([$column])->references('p', ['id']);

        return [
            'a column added' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $t($int('a'), $int('b')),
                [],
                'ALTER TABLE `t` ADD COLUMN `b` INT NULL',
                'ALTER TABLE `t` DROP COLUMN `b`',
            ],
            'a column dropped' => [
                static fn (): Table => $t($int('a'), $int('b')),
                static fn (): Table => $t($int('a')),
                [],
                'ALTER TABLE `t` DROP COLUMN `b`',
                'ALTER TABLE `t` ADD COLUMN `b` INT NULL',
            ],
            'a column changed' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $t(Column::create('a', DataType::BigInt)->nullable(false)->default(0)),
                [],
                'ALTER TABLE `t` MODIFY COLUMN `a` BIGINT NOT NULL DEFAULT 0',
                'ALTER TABLE `t` MODIFY COLUMN `a` INT NULL',
            ],
            'a column renamed' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $t($int('b')),
                ['a' => 'b'],
                'ALTER TABLE `t` RENAME COLUMN `a` TO `b`',
                'ALTER TABLE `t` RENAME COLUMN `b` TO `a`',
            ],
            'a column renamed and changed' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $t(Column::create('b', DataType::BigInt)),
                ['a' => 'b'],
                'ALTER TABLE `t` RENAME COLUMN `a` TO `b`, MODIFY COLUMN `b` BIGINT NULL',
                'ALTER TABLE `t` MODIFY COLUMN `b` INT NULL, RENAME COLUMN `b` TO `a`',
            ],
            'two columns renamed' => [
                static fn (): Table => $t($int('a'), $int('b')),
                static fn (): Table => $t($int('c'), $int('d')),
                ['a' => 'c', 'b' => 'd'],
                'ALTER TABLE `t` RENAME COLUMN `a` TO `c`, RENAME COLUMN `b` TO `d`',
                'ALTER TABLE `t` RENAME COLUMN `d` TO `b`, RENAME COLUMN `c` TO `a`',
            ],
            'columns named by digits alone, one renamed and one of the primary key changed' => [
                static fn (): Table => $t($int('1'), $int('2'))->constraint(PrimaryKey::create('pk')->columns(['2'])),
                static fn (): Table => $t($int('3'), Column::create('2', DataType::BigInt))->constraint(PrimaryKey::create('pk')->columns(['2'])),
                ['1' => '3'],
                'ALTER TABLE `t` RENAME COLUMN `1` TO `3`, MODIFY COLUMN `2` BIGINT NOT NULL',
                'ALTER TABLE `t` MODIFY COLUMN `2` INT NOT NULL, RENAME COLUMN `3` TO `1`',
            ],
            'a foreign key that comes and a CHECK that changes, both NOT VALID' => [
                static fn (): Table => $t($int('a'))->constraint(Check::create('ck')->condition('a > 0')),
                static fn (): Table => $t($int('a'))->constraint(Check::create('ck')->condition('a > 1')->notValid())->constraint($key('a')->notValid()),
                [],
                'ALTER TABLE `t` DROP CONSTRAINT `ck`, ADD CONSTRAINT `ck` CHECK (a > 1) NOT VALID, ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `p` (`id`) NOT VALID',
                'ALTER TABLE `t` DROP CONSTRAINT `fk`, DROP CONSTRAINT `ck`, ADD CONSTRAINT `ck` CHECK (a > 0)',
            ],
            'a column renamed with no rename given, which is dropped and another added' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $t($int('b')),
                [],
                'ALTER TABLE `t` DROP COLUMN `a`, ADD COLUMN `b` INT NULL',
                'ALTER TABLE `t` DROP COLUMN `b`, ADD COLUMN `a` INT NULL',
            ],
            'a column renamed, and another added by its old name' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $t($int('b'), Column::create('a', DataType::VarChar)->length(5)),
                ['a' => 'b'],
                'ALTER TABLE `t` RENAME COLUMN `a` TO `b`, ADD COLUMN `a` VARCHAR(5) NULL',
                'ALTER TABLE `t` DROP COLUMN `a`, RENAME COLUMN `b` TO `a`',
            ],
            'a comment given to a column' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $t($int('a')->comment('Amount')),
                [],
                "ALTER TABLE `t` MODIFY COLUMN `a` INT NULL COMMENT 'Amount'",
                "ALTER TABLE `t` MODIFY COLUMN `a` INT NULL COMMENT ''",
            ],
            'a comment taken from a column' => [
                static fn (): Table => $t($int('a')->comment('Amount')),
                static fn (): Table => $t($int('a')),
                [],
                "ALTER TABLE `t` MODIFY COLUMN `a` INT NULL COMMENT ''",
                "ALTER TABLE `t` MODIFY COLUMN `a` INT NULL COMMENT 'Amount'",
            ],
            'a column changed with an empty comment, which renders as given' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $t(Column::create('a', DataType::BigInt)->comment('')),
                [],
                "ALTER TABLE `t` MODIFY COLUMN `a` BIGINT NULL COMMENT ''",
                'ALTER TABLE `t` MODIFY COLUMN `a` INT NULL',
            ],
            'a change beside a comment that stays' => [
                static fn (): Table => $t($int('a')->comment('Amount')),
                static fn (): Table => $t(Column::create('a', DataType::BigInt)->comment('Amount')),
                [],
                "ALTER TABLE `t` MODIFY COLUMN `a` BIGINT NULL COMMENT 'Amount'",
                "ALTER TABLE `t` MODIFY COLUMN `a` INT NULL COMMENT 'Amount'",
            ],
            'a column marked as the primary key, changed without the mark' => [
                static fn (): Table => $t($int('id')->primaryKey()),
                static fn (): Table => $t(Column::create('id', DataType::BigInt)->primaryKey()),
                [],
                'ALTER TABLE `t` MODIFY COLUMN `id` BIGINT NOT NULL',
                'ALTER TABLE `t` MODIFY COLUMN `id` INT NOT NULL',
            ],
            'a column of a primary key, changed as NOT NULL' => [
                static fn (): Table => $t($int('id'))->constraint(PrimaryKey::create('pk')->columns(['id'])),
                static fn (): Table => $t(Column::create('id', DataType::BigInt))->constraint(PrimaryKey::create('pk')->columns(['id'])),
                [],
                'ALTER TABLE `t` MODIFY COLUMN `id` BIGINT NOT NULL',
                'ALTER TABLE `t` MODIFY COLUMN `id` INT NOT NULL',
            ],
            'a column that joins the primary key' => [
                static fn (): Table => $t($int('id'), $int('b'))->constraint(PrimaryKey::create('pk')->columns(['id'])),
                static fn (): Table => $t($int('id'), $int('b'))->constraint(PrimaryKey::create('pk')->columns(['id', 'b'])),
                [],
                'ALTER TABLE `t` DROP CONSTRAINT `pk`, MODIFY COLUMN `b` INT NOT NULL, ADD CONSTRAINT `pk` PRIMARY KEY (`id`, `b`)',
                'ALTER TABLE `t` DROP CONSTRAINT `pk`, MODIFY COLUMN `b` INT NULL, ADD CONSTRAINT `pk` PRIMARY KEY (`id`)',
            ],
            'an index added' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $t($int('a'))->index(Index::create('ix')->columns(['a'])),
                [],
                'ALTER TABLE `t` ADD INDEX `ix` (`a`)',
                'ALTER TABLE `t` DROP INDEX `ix`',
            ],
            'an index changed' => [
                static fn (): Table => $t($int('a'), $int('b'))->index(Index::create('ix')->columns(['a'])),
                static fn (): Table => $t($int('a'), $int('b'))->index(Index::create('ix')->columns(['a', 'b'])->unique()),
                [],
                'ALTER TABLE `t` DROP INDEX `ix`, ADD UNIQUE INDEX `ix` (`a`, `b`)',
                'ALTER TABLE `t` DROP INDEX `ix`, ADD INDEX `ix` (`a`)',
            ],
            'an index on an expression of a renamed column, dropped and created again' => [
                static fn (): Table => $t($int('a'))->index(Index::create('ix')->columns([Expr::func('ABS', 'a')])),
                static fn (): Table => $t($int('b'))->index(Index::create('ix')->columns([Expr::func('ABS', 'b')])),
                ['a' => 'b'],
                'ALTER TABLE `t` DROP INDEX `ix`, RENAME COLUMN `a` TO `b`, ADD INDEX `ix` ((ABS(`b`)))',
                'ALTER TABLE `t` DROP INDEX `ix`, RENAME COLUMN `b` TO `a`, ADD INDEX `ix` ((ABS(`a`)))',
            ],
            'a foreign key changed' => [
                static fn (): Table => $t($int('a'))->constraint($key('a')),
                static fn (): Table => $t($int('a'))->constraint($key('a')->onDelete(ForeignKeyAction::CASCADE)),
                [],
                'ALTER TABLE `t` DROP CONSTRAINT `fk`, ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `p` (`id`) ON DELETE CASCADE',
                'ALTER TABLE `t` DROP CONSTRAINT `fk`, ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `p` (`id`)',
            ],
            'a check on a renamed column, dropped and added again' => [
                static fn (): Table => $t($int('a'))->constraint(Check::create('ck')->condition('a > 0')),
                static fn (): Table => $t($int('b'))->constraint(Check::create('ck')->condition('b > 0')),
                ['a' => 'b'],
                'ALTER TABLE `t` DROP CONSTRAINT `ck`, RENAME COLUMN `a` TO `b`, ADD CONSTRAINT `ck` CHECK (b > 0)',
                'ALTER TABLE `t` DROP CONSTRAINT `ck`, RENAME COLUMN `b` TO `a`, ADD CONSTRAINT `ck` CHECK (a > 0)',
            ],
            'the table renamed' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => Table::create('u')->column($int('a')),
                [],
                'ALTER TABLE `t` RENAME TO `u`',
                'ALTER TABLE `u` RENAME TO `t`',
            ],
            'the table renamed in its schema' => [
                static fn (): Table => Table::create('rep.t')->column($int('a')),
                static fn (): Table => Table::create('rep.u')->column($int('a')),
                [],
                'ALTER TABLE `rep`.`t` RENAME TO `u`',
                'ALTER TABLE `rep`.`u` RENAME TO `t`',
            ],
            'the table renamed in its schema, to a name with a dot' => [
                static fn (): Table => Table::create('rep.t')->column($int('a')),
                static fn (): Table => Table::create('rep.t\.2')->column($int('a')),
                [],
                'ALTER TABLE `rep`.`t` RENAME TO `t.2`',
                'ALTER TABLE `rep`.`t.2` RENAME TO `t`',
            ],
            'a comment given to the table' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $t($int('a'))->comment('Orders'),
                [],
                "ALTER TABLE `t` COMMENT 'Orders'",
                "ALTER TABLE `t` COMMENT ''",
            ],
            'the comment of the table changed' => [
                static fn (): Table => $t($int('a'))->comment('Orders'),
                static fn (): Table => $t($int('a'))->comment('Sales'),
                [],
                "ALTER TABLE `t` COMMENT 'Sales'",
                "ALTER TABLE `t` COMMENT 'Orders'",
            ],
            'the comment taken from the table' => [
                static fn (): Table => $t($int('a'))->comment('Orders'),
                static fn (): Table => $t($int('a')),
                [],
                "ALTER TABLE `t` COMMENT ''",
                "ALTER TABLE `t` COMMENT 'Orders'",
            ],
            'every kind, in its order' => [
                static fn (): Table => $t(Column::create('id', DataType::Int)->nullable(false), $int('a'), $int('legacy'), Column::create('note', DataType::VarChar)->length(10))
                    ->constraint(PrimaryKey::create('pk')->columns(['id']))
                    ->constraint($key('a'))
                    ->index(Index::create('ix_legacy')->columns(['legacy']))
                    ->index(Index::create('ix_note')->columns(['note']))
                    ->comment('Old'),
                static fn (): Table => Table::create('u')
                    ->columns(Column::create('id', DataType::BigInt)->nullable(false), $int('a'), Column::create('remark', DataType::VarChar)->length(20), $int('status'))
                    ->constraint(PrimaryKey::create('pk')->columns(['id']))
                    ->constraint($key('a')->onDelete(ForeignKeyAction::CASCADE))
                    ->index(Index::create('ix_note')->columns(['remark']))
                    ->index(Index::create('ix_status')->columns(['status']))
                    ->comment('New'),
                ['note' => 'remark'],
                'ALTER TABLE `t` DROP INDEX `ix_legacy`, DROP CONSTRAINT `fk`, DROP COLUMN `legacy`, RENAME TO `u`, RENAME COLUMN `note` TO `remark`, '
                . 'MODIFY COLUMN `id` BIGINT NOT NULL, MODIFY COLUMN `remark` VARCHAR(20) NULL, ADD COLUMN `status` INT NULL, '
                . "ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `p` (`id`) ON DELETE CASCADE, ADD INDEX `ix_status` (`status`), COMMENT 'New'",
                "ALTER TABLE `u` COMMENT 'Old', DROP INDEX `ix_status`, DROP CONSTRAINT `fk`, DROP COLUMN `status`, MODIFY COLUMN `remark` VARCHAR(10) NULL, "
                . 'MODIFY COLUMN `id` INT NOT NULL, RENAME COLUMN `remark` TO `note`, RENAME TO `t`, ADD COLUMN `legacy` INT NULL, '
                . 'ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `p` (`id`), ADD INDEX `ix_legacy` (`legacy`)',
            ],
        ];
    }

    /**
     * Two definitions of the same table give an ALTER TABLE with no operation, which renders as no
     * statement does, so what the engine keeps alike is alike: an empty comment is none, a column of
     * the primary key is NOT NULL, an index is what its statement takes on no table, and a key on a
     * renamed column, or a foreign key that references the table, follows the rename.
     *
     * @param Closure(): Table          $before
     * @param Closure(): Table          $after
     * @param array<int|string, string> $renames
     */
    #[DataProvider('sameProvider')]
    public function testTwoDefinitionsOfTheSameTableGiveNoOperation(Closure $before, Closure $after, array $renames): void
    {
        $diff = Schema::diff($before(), $after(), $renames);
        $renamed = array_map(static fn (array $operation): string => $operation['type'], $diff->alterOperations);

        $this->assertSame(array_fill(0, count($renames), 'RENAME COLUMN'), $renamed);
    }

    /** @return array<string, array{Closure(): Table, Closure(): Table, array<int|string, string>}> */
    public static function sameProvider(): array
    {
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $t = static fn (Column ...$columns): Table => Table::create('t')->columns(...$columns);

        return [
            'every part alike' => [
                static fn (): Table => $t($int('a'), $int('b'))->index(Index::create('ix')->columns(['a']))->constraint(UniqueKey::create('uq')->columns(['b']))->comment('x'),
                static fn (): Table => $t($int('a'), $int('b'))->index(Index::create('ix')->columns(['a']))->constraint(UniqueKey::create('uq')->columns(['b']))->comment('x'),
                [],
            ],
            'a comment that is empty, and one that is none' => [
                static fn (): Table => $t($int('a')->comment(''))->comment(''),
                static fn (): Table => $t($int('a')),
                [],
            ],
            'a column of the primary key, nullable and NOT NULL' => [
                static fn (): Table => $t($int('id'), $int('k')->primaryKey())->constraint(PrimaryKey::create('pk')->columns(['id'])),
                static fn (): Table => $t($int('id')->nullable(false), $int('k')->primaryKey()->nullable(false))->constraint(PrimaryKey::create('pk')->columns(['id'])),
                [],
            ],
            'an index by what its statement takes alone' => [
                static fn (): Table => $t($int('a'))->index(Index::create('ix')->table('t')->columns(['a'])),
                static fn (): Table => $t($int('a'))->index(Index::create('ix')->columns(['a'])->ifNotExists()->concurrently()),
                [],
            ],
            'an index named with a dot, escaped in the first' => [
                static fn (): Table => $t($int('a'))->index(Index::create('t\.ix')->columns(['a'])),
                static fn (): Table => $t($int('a'))->index(Index::create('t.ix')->columns(['a'])),
                [],
            ],
            'an index named with a dot, escaped in the second' => [
                static fn (): Table => $t($int('a'))->index(Index::create('t.ix')->columns(['a'])),
                static fn (): Table => $t($int('a'))->index(Index::create('t\.ix')->columns(['a'])),
                [],
            ],
            'a column named with a backslash, by hand and through Name::escape()' => [
                static fn (): Table => $t($int(Name::escape('App\Id'))),
                static fn (): Table => $t($int('App\Id')),
                [],
            ],
            'a constraint NOT VALID, and one that is not' => [
                static fn (): Table => $t($int('a'))->constraint(Check::create('ck')->condition('a > 0')->notValid())->constraint(ForeignKey::create('fk')->columns(['a'])->references('p', ['id'])),
                static fn (): Table => $t($int('a'))->constraint(Check::create('ck')->condition('a > 0'))->constraint(ForeignKey::create('fk')->columns(['a'])->references('p', ['id'])->notValid()),
                [],
            ],
            'a constraint with no name in both' => [
                static fn (): Table => $t($int('a'))->constraint(UniqueKey::create()->columns(['a'])),
                static fn (): Table => $t($int('a'))->constraint(UniqueKey::create()->columns(['a'])),
                [],
            ],
            'the keys on a renamed column' => [
                static fn (): Table => $t($int('a'), $int('c'))
                    ->index(Index::create('ix')->columns(['a', new Order('c', Direction::DESC)])->include(['c']))
                    ->index(Index::create('iy')->columns([new Order('a', Direction::DESC)])->include(['a']))
                    ->constraint(UniqueKey::create()->columns(['a']))
                    ->constraint(UniqueKey::create('uq')->columns(['c', 'a']))
                    ->constraint(PrimaryKey::create('pk')->columns(['a']))
                    ->constraint(ForeignKey::create('fk')->columns(['a'])->references('p', ['id'])),
                static fn (): Table => $t($int('b'), $int('c'))
                    ->index(Index::create('ix')->columns(['b', new Order('c', Direction::DESC)])->include(['c']))
                    ->index(Index::create('iy')->columns([new Order('b', Direction::DESC)])->include(['b']))
                    ->constraint(UniqueKey::create()->columns(['b']))
                    ->constraint(UniqueKey::create('uq')->columns(['c', 'b']))
                    ->constraint(PrimaryKey::create('pk')->columns(['b']))
                    ->constraint(ForeignKey::create('fk')->columns(['b'])->references('p', ['id'])),
                ['a' => 'b'],
            ],
            'a foreign key that references the table, renamed with its column' => [
                static fn (): Table => $t($int('id'), $int('parent'))->constraint(ForeignKey::create('fk')->columns(['parent'])->references('t', ['id'])),
                static fn (): Table => Table::create('t')->columns($int('key'), $int('parent'))->constraint(ForeignKey::create('fk')->columns(['parent'])->references('t', ['key'])),
                ['id' => 'key'],
            ],
        ];
    }

    /**
     * A constraint with no name that comes is added, beside one with a name, and the ALTER TABLE then
     * cannot be reversed, as no name drops it.
     */
    public function testAConstraintWithNoNameIsAddedAndCannotBeDropped(): void
    {
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $diff = Schema::diff(
            Table::create('t')->column($int('a'))->constraint(Check::create('ck')->condition('a < 9')),
            Table::create('t')->column($int('a'))->constraint(Expr::raw('CHECK (a > 0)'))->constraint(Check::create('ck')->condition('a < 9'))->constraint(UniqueKey::create()->columns(['a']))
        );

        $this->assertSame('ALTER TABLE `t` ADD CHECK (a > 0), ADD UNIQUE (`a`)', (string) $diff);
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('A constraint added to t with no name cannot be dropped by one; name it.');

        $diff->reverse();
    }

    /** A foreign key that references the table follows its rename too, and the table is renamed alone. */
    public function testAForeignKeyThatReferencesTheTableFollowsItsRename(): void
    {
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $before = Table::create('t')->columns($int('id'), $int('parent'))->constraint(ForeignKey::create('fk')->columns(['parent'])->references('t', ['id']));
        $after = Table::create('u')->columns($int('id'), $int('parent'))->constraint(ForeignKey::create('fk')->columns(['parent'])->references('u', ['id']));

        $this->assertSame('ALTER TABLE `t` RENAME TO `u`', (string) Schema::diff($before, $after));
    }

    /**
     * The diff holds copies of the definitions it is given, and changes neither: a change to a
     * definition after the diff leaves the ALTER TABLE as it was, and the definitions keep their
     * table and their own names.
     */
    public function testTheDiffHoldsCopiesOfTheDefinitions(): void
    {
        $dropped = Column::create('legacy', DataType::Int);
        $added = Column::create('plan', DataType::Int);
        $changed = Column::create('id', DataType::BigInt);
        $index = Index::create('ix')->table('u')->columns(['plan']);
        $oldIndex = Index::create('iy')->table('t')->columns(['legacy']);
        $key = UniqueKey::create('uq')->columns(['plan']);
        $oldKey = UniqueKey::create('uq_old')->columns(['legacy']);
        $before = Table::create('t')->columns(Column::create('id', DataType::Int), $dropped)->index($oldIndex)->constraint($oldKey);
        $after = Table::create('u')->columns($changed, $added)->index($index)->constraint($key);
        $diff = Schema::diff($before, $after);
        $sql = (string) $diff;
        $reversed = (string) $diff->reverse();

        foreach ([$dropped, $added, $changed] as $column) {
            $column->name('x')->nullable(false);
        }
        $index->columns(['x']);
        $oldIndex->columns(['x']);
        $key->columns(['x']);
        $oldKey->columns(['x']);

        $this->assertSame(
            'ALTER TABLE `t` DROP INDEX `iy`, DROP CONSTRAINT `uq_old`, DROP COLUMN `legacy`, RENAME TO `u`, MODIFY COLUMN `id` BIGINT NULL, '
            . 'ADD COLUMN `plan` INT NULL, ADD CONSTRAINT `uq` UNIQUE (`plan`), ADD INDEX `ix` (`plan`)',
            $sql
        );
        $this->assertSame($sql, (string) $diff);
        $this->assertSame($reversed, (string) $diff->reverse());
        $this->assertSame(['u', 't', 'id'], [$index->table, $oldIndex->table, $before->columns[0]?->name]);
    }

    /**
     * The diff leaves the definitions it compares as they were, whatever it follows or changes in
     * them: keys and an index that follow a renamed column, an index the other definition holds on
     * another table and guarded, and a column whose empty comment compares as none.
     */
    public function testTheDiffLeavesItsDefinitionsAsTheyWere(): void
    {
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $before = Table::create('t')
            ->columns($int('a'), $int('id'), $int('c')->comment(''))
            ->constraint(PrimaryKey::create('pk')->columns(['a']))
            ->constraint(UniqueKey::create('uq')->columns(['a']))
            ->constraint(ForeignKey::create('fk')->columns(['a'])->references('t', ['id']))
            ->index(Index::create('ix')->table('t')->columns(['a', new Order('c', Direction::DESC)])->include(['a']))
            ->index(Index::create('iy')->columns(['c']))
        ;
        $after = Table::create('t')
            ->columns($int('b'), $int('id'), Column::create('c', DataType::BigInt))
            ->constraint(PrimaryKey::create('pk')->columns(['b']))
            ->constraint(UniqueKey::create('uq')->columns(['b']))
            ->constraint(ForeignKey::create('fk')->columns(['b'])->references('t', ['id']))
            ->index(Index::create('ix')->ifNotExists()->concurrently()->columns(['b', new Order('c', Direction::DESC)])->include(['b']))
            ->index(Index::create('iy')->table('t')->columns(['c'])->unique())
        ;
        $definitions = serialize([$before, $after]);

        $diff = Schema::diff($before, $after, ['a' => 'b']);

        $this->assertSame(
            'ALTER TABLE `t` DROP INDEX `iy`, RENAME COLUMN `a` TO `b`, MODIFY COLUMN `c` BIGINT NULL, ADD UNIQUE INDEX `iy` (`c`)',
            (string) $diff
        );
        $this->assertSame($definitions, serialize([$before, $after]));
    }

    /**
     * The diff runs as each dialect's statements, which split it where the engine takes it only in
     * parts: MariaDB before 12.1 takes a foreign key added again apart from its drop, and no MariaDB
     * a column changed beside its rename; PostgreSQL takes a rename alone, and a comment apart. A
     * table renamed gets its new name last on MariaDB, in both directions, so a foreign key on the
     * table itself is added again by the name the table has until then (#163).
     */
    public function testADiffRunsAsEachDialectSplitsIt(): void
    {
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $key = static fn (): ForeignKey => ForeignKey::create('fk')->columns(['a'])->references('p', ['id']);
        $diff = Schema::diff(
            Table::create('t')->columns($int('a'), $int('note'))->constraint($key())->comment('Old'),
            Table::create('t')->columns($int('a'), $int('remark'))->constraint($key()->onDelete(ForeignKeyAction::CASCADE))->comment('New'),
            ['note' => 'remark']
        );
        $add = 'ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `p` (`id`) ON DELETE CASCADE';
        $changed = Schema::diff(Table::create('t')->column($int('note')), Table::create('t')->column(Column::create('remark', DataType::BigInt)), ['note' => 'remark']);

        $this->assertSame(["ALTER TABLE `t` DROP FOREIGN KEY `fk`, RENAME COLUMN `note` TO `remark`, {$add}, COMMENT 'New'"], $diff->toStatements(new MariaDbDialect('12.1')));
        $this->assertSame(['ALTER TABLE `t` DROP FOREIGN KEY `fk`, RENAME COLUMN `note` TO `remark`', "ALTER TABLE `t` {$add}, COMMENT 'New'"], $diff->toStatements(new MariaDbDialect('11.8')));
        $this->assertSame([
            'ALTER TABLE "t" DROP CONSTRAINT "fk"',
            'ALTER TABLE "t" RENAME COLUMN "note" TO "remark"',
            'ALTER TABLE "t" ADD CONSTRAINT "fk" FOREIGN KEY ("a") REFERENCES "p" ("id") ON DELETE CASCADE',
            'COMMENT ON TABLE "t" IS \'New\'',
        ], $diff->toStatements(new PostgresDialect('17')));
        $this->assertSame(['ALTER TABLE `t` RENAME COLUMN `note` TO `remark`', 'ALTER TABLE `t` MODIFY COLUMN `remark` BIGINT NULL'], $changed->toStatements(new MariaDbDialect('13.1')));

        $own = static fn (string $table): ForeignKey => ForeignKey::create('fk_up')->columns(['up'])->references($table, ['id']);
        $renamed = Schema::diff(
            Table::create('t')->columns($int('id'), $int('up'), $int('a'))->constraint($key())->constraint($own('t')),
            Table::create('u')->columns($int('id'), $int('up'), Column::create('a', DataType::BigInt))->constraint($key())->constraint($own('u')->onDelete(ForeignKeyAction::CASCADE)),
        );
        $this->assertSame([
            'ALTER TABLE `t` DROP FOREIGN KEY `fk_up`, MODIFY COLUMN `a` BIGINT NULL, ADD CONSTRAINT `fk_up` FOREIGN KEY (`up`) REFERENCES `t` (`id`) ON DELETE CASCADE',
            'ALTER TABLE `t` RENAME TO `u`',
        ], $renamed->toStatements(new MariaDbDialect('13.1')));
        $this->assertSame([
            'ALTER TABLE `u` DROP FOREIGN KEY `fk_up`, MODIFY COLUMN `a` INT NULL, ADD CONSTRAINT `fk_up` FOREIGN KEY (`up`) REFERENCES `u` (`id`)',
            'ALTER TABLE `u` RENAME TO `t`',
        ], $renamed->reverse()->toStatements(new MariaDbDialect('13.1')));
    }

    /**
     * On PostgreSQL a column of a diff leaves out the type both definitions give it, and one that differs
     * in its comment alone gets no ALTER TABLE, whichever way the diff goes (#182).
     */
    public function testADiffOnPostgresWritesNoTypeThatStaysTheSame(): void
    {
        $email = static fn (): Column => Column::create('email', DataType::VarChar)->length(255);
        $plan = static fn (): Column => Column::create('plan', DataType::VarChar)->length(10);
        $diff = Schema::diff(
            Table::create('users')->columns($email()->nullable(false), $plan()->comment('free or paid'), Column::create('visits', DataType::Int)),
            Table::create('users')->columns($email()->default('none'), $plan(), Column::create('visits', DataType::BigInt))
        );

        $this->assertSame([
            'ALTER TABLE "users" ALTER COLUMN "email" DROP NOT NULL, ALTER COLUMN "email" SET DEFAULT \'none\', '
            . 'ALTER COLUMN "visits" TYPE BIGINT, ALTER COLUMN "visits" DROP NOT NULL, ALTER COLUMN "visits" DROP DEFAULT',
            'COMMENT ON COLUMN "users"."plan" IS \'\'',
        ], $diff->toStatements(new PostgresDialect()));
        $this->assertSame([
            'ALTER TABLE "users" ALTER COLUMN "visits" TYPE INT, ALTER COLUMN "visits" DROP NOT NULL, ALTER COLUMN "visits" DROP DEFAULT, '
            . 'ALTER COLUMN "email" SET NOT NULL, ALTER COLUMN "email" DROP DEFAULT',
            'COMMENT ON COLUMN "users"."plan" IS \'free or paid\'',
        ], $diff->reverse()->toStatements(new PostgresDialect()));
    }

    /**
     * On PostgreSQL a diff that widens the primary key and changes the expression of a generated column is
     * two ALTER TABLE, which PostgreSQL fails to run as one, whichever way the diff goes (#186).
     */
    public function testADiffOnPostgresChangesATypeAheadOfAnExpression(): void
    {
        $orders = static fn (DataType $id, int $times): Table => Table::create('orders')
            ->columns(Column::create('id', $id)->nullable(false), Column::create('price', DataType::Int), Column::create('total', DataType::Int)->generatedAs(Expr::mul('price', $times), stored: true))
            ->constraint(PrimaryKey::create('pk_orders')->columns(['id']))
        ;
        $diff = Schema::diff($orders(DataType::Int, 2), $orders(DataType::BigInt, 3));

        $this->assertSame([
            'ALTER TABLE "orders" ALTER COLUMN "id" TYPE BIGINT, ALTER COLUMN "id" SET NOT NULL, ALTER COLUMN "id" DROP DEFAULT',
            'ALTER TABLE "orders" ALTER COLUMN "total" DROP NOT NULL, ALTER COLUMN "total" SET EXPRESSION AS (("price" * 3))',
        ], $diff->toStatements(new PostgresDialect('18')));
        $this->assertSame([
            'ALTER TABLE "orders" ALTER COLUMN "id" TYPE INT, ALTER COLUMN "id" SET NOT NULL, ALTER COLUMN "id" DROP DEFAULT',
            'ALTER TABLE "orders" ALTER COLUMN "total" DROP NOT NULL, ALTER COLUMN "total" SET EXPRESSION AS (("price" * 2))',
        ], $diff->reverse()->toStatements(new PostgresDialect('18')));
    }

    /** On MariaDB a diff renames a table within its schema, under its prefix, where its reverse finds it (#162). */
    public function testADiffInASchemaKeepsTheTableUnderItsPrefixOnMariaDb(): void
    {
        $diff = Schema::diff(
            Table::create('rep.t')->column(Column::create('a', DataType::Int)),
            Table::create('rep.u')->column(Column::create('b', DataType::BigInt)),
            ['a' => 'b']
        );

        $this->assertSame([
            'ALTER TABLE `rep_t` RENAME COLUMN `a` TO `b`',
            'ALTER TABLE `rep_t` MODIFY COLUMN `b` BIGINT NULL',
            'ALTER TABLE `rep_t` RENAME TO `rep_u`',
        ], $diff->toStatements(new MariaDbDialect('13.1')));
        $this->assertSame([
            'ALTER TABLE `rep_u` MODIFY COLUMN `b` INT NULL',
            'ALTER TABLE `rep_u` RENAME COLUMN `b` TO `a`',
            'ALTER TABLE `rep_u` RENAME TO `rep_t`',
        ], $diff->reverse()->toStatements(new MariaDbDialect('13.1')));
    }

    /**
     * @param Closure(): Table          $before
     * @param Closure(): Table          $after
     * @param array<int|string, string> $renames
     */
    #[DataProvider('refusedDiffProvider')]
    public function testADiffOfWhatItCannotChangeIsRefused(Closure $before, Closure $after, array $renames, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Schema::diff($before(), $after(), $renames);
    }

    /** @return array<string, array{Closure(): Table, Closure(): Table, array<int|string, string>, string}> */
    public static function refusedDiffProvider(): array
    {
        $int = static fn (string $name): Column => Column::create($name, DataType::Int);
        $t = static fn (Column ...$columns): Table => Table::create('t')->columns(...$columns);
        $u = static fn (Column ...$columns): Table => Table::create('u')->columns(...$columns);

        return [
            'an ALTER TABLE as the table as it is' => [
                static fn (): Table => Table::alter('t'),
                static fn (): Table => $t($int('a')),
                [],
                'diff() compares two definitions from Table::create(), and the one of t is from Table::alter().',
            ],
            'a DROP TABLE as the table as it will be' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => Table::drop('u'),
                [],
                'diff() compares two definitions from Table::create(), and the one of u is from Table::drop().',
            ],
            'a table moved to another schema' => [
                static fn (): Table => Table::create('rep.t'),
                static fn (): Table => Table::create('arch.t'),
                [],
                'diff() renames rep.t within its schema, and arch.t is in another.',
            ],
            'a table moved out of its schema' => [
                static fn (): Table => Table::create('rep.t'),
                static fn (): Table => Table::create('t'),
                [],
                'diff() renames rep.t within its schema, and t is in another.',
            ],
            'a table moved to a schema whose name differs in its first letter alone' => [
                static fn (): Table => Table::create('a.t'),
                static fn (): Table => Table::create('b.t'),
                [],
                'diff() renames a.t within its schema, and b.t is in another.',
            ],
            'a rename of a column the table has not' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $u($int('b')),
                ['x' => 'b'],
                'diff() renames x to b, and t has no column x.',
            ],
            'a rename to a column the table will not have' => [
                static fn (): Table => $t($int('a')),
                static fn (): Table => $u($int('b')),
                ['a' => 'x'],
                'diff() renames a to x, and u has no column x.',
            ],
            'a rename to a name the table has' => [
                static fn (): Table => $t($int('a'), $int('b')),
                static fn (): Table => $t($int('b')),
                ['a' => 'b'],
                'diff() renames a to b, and t has a column b already.',
            ],
            'two renames to one name' => [
                static fn (): Table => $t($int('a'), $int('c')),
                static fn (): Table => $t($int('b')),
                ['a' => 'b', 'c' => 'b'],
                'diff() renames c to b, and another column is renamed to b.',
            ],
            'a constraint with no name that goes' => [
                static fn (): Table => $t($int('a'))->constraint(UniqueKey::create()->columns(['a'])),
                static fn (): Table => $t($int('a'))->constraint(UniqueKey::create('uq')->columns(['a'])),
                [],
                'diff() would drop UNIQUE (`a`) from t, which has no name to drop it by; name it in both definitions.',
            ],
            'a column that gains the primary key mark' => [
                static fn (): Table => $t($int('id')),
                static fn (): Table => $t($int('id')->primaryKey()),
                [],
                'diff() would change the primary key of id through its primaryKey() mark, which names no key to drop; give the table a PrimaryKey with a name.',
            ],
            'a column that loses the primary key mark' => [
                static fn (): Table => $t($int('id')->primaryKey()),
                static fn (): Table => $t($int('id'))->constraint(PrimaryKey::create('pk')->columns(['id'])),
                [],
                'diff() would change the primary key of id through its primaryKey() mark, which names no key to drop; give the table a PrimaryKey with a name.',
            ],
        ];
    }
}
