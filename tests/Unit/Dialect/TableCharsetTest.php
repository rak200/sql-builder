<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\TableRenderer as MariaDbTableRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\TableRenderer as PostgresTableRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\TableRenderer as SqliteTableRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * The default character set and collation of a table (#196), which MariaDB has and PostgreSQL and SQLite
 * refuse, and what a diff changes with them. Each form was run on MariaDB 10.4, 11.8 and 13.1.
 *
 * @internal
 */
#[CoversClass(DataType::class)]
#[CoversClass(MariaDbTableRenderer::class)]
#[CoversClass(PostgresTableRenderer::class)]
#[CoversClass(Schema::class)]
#[CoversClass(SqliteTableRenderer::class)]
#[CoversClass(Table::class)]
#[CoversClass(TableRenderer::class)]
final class TableCharsetTest extends TestCase
{
    public function testATableHasNoneUntilItIsGivenOne(): void
    {
        $table = Table::create('t')->column(Column::create('a', DataType::Int));

        $this->assertNull($table->charset);
        $this->assertNull($table->collation);
        $this->assertSame('CREATE TABLE `t` (`a` INT NULL)', $table->toSql(new MariaDbDialect()));
    }

    public function testItGoesAfterTheDefinitionsAndBeforeTheComment(): void
    {
        $table = static fn (): Table => Table::create('t')->column(Column::create('a', DataType::Int));

        foreach ([new MariaDbDialect(), new DefaultDialect()] as $dialect) {
            $this->assertSame('CREATE TABLE `t` (`a` INT NULL) CHARACTER SET `utf8mb4`', $table()->charset('utf8mb4')->toSql($dialect));
            $this->assertSame(
                "CREATE TABLE `t` (`a` INT NULL) CHARACTER SET `utf8mb4` COLLATE `utf8mb4_bin` COMMENT 'x'",
                $table()->comment('x')->charset('utf8mb4', 'utf8mb4_bin')->toSql($dialect)
            );
        }
    }

    /** A dot in the character set is part of it, as no name of one has two parts. */
    public function testEachNameIsQuoted(): void
    {
        $this->assertSame('ALTER TABLE `t` CHARACTER SET `a``.b` COLLATE `c``d`', Table::alter('t')->charset('a`.b', 'c`d')->toSql(new MariaDbDialect()));
    }

    /** The table that is created is left without one, as an ALTER TABLE changes no definition. */
    public function testAnAlterTableQueuesTheChange(): void
    {
        $alter = Table::alter('t')->charset('utf8mb4', 'utf8mb4_bin');

        $this->assertNull($alter->charset);
        $this->assertSame('ALTER TABLE `t` CHARACTER SET `utf8mb4` COLLATE `utf8mb4_bin`', $alter->toSql(new MariaDbDialect()));
        $this->assertSame(['ALTER TABLE `t` CHARACTER SET `utf8mb4` COLLATE `utf8mb4_bin`'], $alter->toStatements(new MariaDbDialect()));
    }

    /** A column that takes the table's takes the one its ALTER TABLE leaves, so the change runs in the first. */
    public function testMariaDbChangesItBeforeWhatTakesIt(): void
    {
        $this->assertSame(
            [
                'ALTER TABLE `t` CHARACTER SET `utf8mb4`, RENAME COLUMN `a` TO `b`',
                'ALTER TABLE `t` MODIFY COLUMN `b` TEXT NULL',
                'ALTER TABLE `t` RENAME TO `u`',
            ],
            Table::alter('t')
                ->renameTo('u')
                ->renameColumn('a', 'b')
                ->modifyColumn(Column::create('b', DataType::Text))
                ->charset('utf8mb4')
                ->toStatements(new MariaDbDialect('10.6'))
        );
    }

    public function testAChangeIsUndoneWhereItHoldsWhatItWas(): void
    {
        $alter = Table::alter('t')->charset('utf8mb4', 'utf8mb4_bin', from: 'latin1', fromCollation: 'latin1_bin');

        $this->assertSame('ALTER TABLE `t` CHARACTER SET `latin1` COLLATE `latin1_bin`', (string) $alter->reverse());
        $this->assertSame('ALTER TABLE `t` CHARACTER SET `utf8mb4` COLLATE `utf8mb4_bin`', (string) $alter->reverse()->reverse());
        $this->assertSame('ALTER TABLE `t` CHARACTER SET `latin1`', (string) Table::alter('t')->charset('utf8mb4', from: 'latin1')->reverse());
    }

    public function testAChangeThatHoldsNoneIsIrreversible(): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('charset() holds the character set of t as it will be, not as it was, so it cannot be reversed; give it the one it was, as from.');

        Table::alter('t')->charset('utf8mb4')->reverse();
    }

    #[DataProvider('refusedProvider')]
    public function testAnEngineWithNoneRefusesIt(Table $table, Dialect $dialect, string $message): void
    {
        foreach ([$table->toSql(...), $table->toStatements(...)] as $render) {
            try {
                $render($dialect);
                $this->fail('The character set was rendered, or lost.');
            } catch (UnsupportedFeatureException $refusal) {
                $this->assertSame($message, $refusal->getMessage());
            }
        }
    }

    /** @return iterable<string, array{Table, Dialect, string}> */
    public static function refusedProvider(): iterable
    {
        $dialects = [
            'PostgreSQL' => [new PostgresDialect(), 'PostgreSQL has one character set for the whole database, and a collation on each column; drop charset() from t.'],
            'SQLite' => [new SqliteDialect(), 'SQLite has one character set for the whole database; drop charset() from t.'],
        ];

        foreach ($dialects as $name => [$dialect, $message]) {
            yield "CREATE TABLE on {$name}" => [Table::create('t')->column(Column::create('a', DataType::Int))->charset('utf8mb4', 'utf8mb4_bin'), $dialect, $message];

            yield "ALTER TABLE on {$name}" => [Table::alter('t')->charset('utf8mb4'), $dialect, $message];
        }
    }

    /** A dialect that takes the character set and creates its indexes apart keeps it on the table. */
    public function testATableSplitFromItsIndexesKeepsIt(): void
    {
        $dialect = new class extends DefaultDialect {
            protected function tableRenderer(): TableRenderer
            {
                return new class($this) extends TableRenderer {
                    protected function indexesApart(): bool
                    {
                        return true;
                    }
                };
            }
        };

        $this->assertSame(
            ['CREATE TABLE `t` (`a` INT NULL) CHARACTER SET `ascii` COLLATE `ascii_bin`', 'CREATE INDEX `i` ON `t` (`a`)'],
            Table::create('t')->column(Column::create('a', DataType::Int))->index(Index::create('i')->columns(['a']))->charset('ascii', 'ascii_bin')->toStatements($dialect)
        );
    }

    /**
     * The columns that name neither a character set nor a collation change with the table's, though both
     * definitions write them alike. One that names either, and one that is no text, stay.
     */
    public function testADiffChangesTheColumnsThatTakeTheTables(): void
    {
        $table = static fn (string $charset, ?string $collation): Table => Table::create('t')->charset($charset, $collation)->columns(
            Column::create('name', DataType::VarChar)->length(20)->nullable(false),
            Column::create('kind', DataType::Enum)->values(['x']),
            Column::create('code', DataType::Text)->charset('ascii'),
            Column::create('sort', DataType::Text)->collation('ascii_bin'),
            Column::create('data', DataType::Json),
            Column::create('n', DataType::Int),
        );
        $diff = Schema::diff($table('latin1', 'latin1_bin'), $table('utf8mb4', null));

        $this->assertSame("ALTER TABLE `t` CHARACTER SET `utf8mb4`, MODIFY COLUMN `name` VARCHAR(20) NOT NULL, MODIFY COLUMN `kind` ENUM('x') NULL", (string) $diff);
        $this->assertSame("ALTER TABLE `t` MODIFY COLUMN `kind` ENUM('x') NULL, MODIFY COLUMN `name` VARCHAR(20) NOT NULL, CHARACTER SET `latin1` COLLATE `latin1_bin`", (string) $diff->reverse());
        $this->assertSame([], Schema::diff($table('latin1', 'latin1_bin'), $table('latin1', 'latin1_bin'))->alterOperations);
        $this->assertStringContainsString('CHARACTER SET `latin1`, MODIFY COLUMN `name`', (string) Schema::diff($table('latin1', 'latin1_bin'), $table('latin1', null)));
    }

    public function testADiffOfATableThatNamedNoneRunsAndIsIrreversible(): void
    {
        $table = static fn (): Table => Table::create('t')->column(Column::create('a', DataType::Text));
        $diff = Schema::diff($table(), $table()->charset('utf8mb4'));

        $this->assertSame('ALTER TABLE `t` CHARACTER SET `utf8mb4`, MODIFY COLUMN `a` TEXT NULL', (string) $diff);
        $this->expectException(IrreversibleException::class);

        $diff->reverse();
    }

    public function testADiffThatWouldLeaveTheTableWithoutOneIsRefused(): void
    {
        $table = static fn (string $name): Table => Table::create($name)->column(Column::create('a', DataType::Text));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('diff() would take the character set latin1 off u, and no definition says which one its database gives it; name it with charset() in both.');

        Schema::diff($table('t')->charset('latin1'), $table('u'));
    }

    #[DataProvider('typeProvider')]
    public function testTheTypesOfAText(DataType $type): void
    {
        $this->assertSame(in_array($type->name, ['Char', 'VarChar', 'TinyText', 'Text', 'MediumText', 'LongText', 'Enum', 'Set'], true), $type->isText());
    }

    /** @return iterable<string, array{DataType}> */
    public static function typeProvider(): iterable
    {
        foreach (DataType::cases() as $type) {
            yield $type->name => [$type];
        }
    }
}
