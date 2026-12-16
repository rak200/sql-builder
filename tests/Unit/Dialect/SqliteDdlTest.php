<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ColumnRenderer as BaseColumnRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\ColumnRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\ForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\IndexRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\NextValueExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\SchemaRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\UniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\ViewRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * DDL in SQLite's own terms: its type names, AUTOINCREMENT, a primary key that refuses NULL, the
 * one operation of an ALTER TABLE, and TRUNCATE as a DELETE.
 *
 * Each form was executed against SQLite 3.40, 3.46 and 3.54 when it was written (#72), and each
 * refusal is one that 3.40 and 3.46 reject or, for a DEFAULT beside AUTOINCREMENT, ignore.
 *
 * @internal
 */
#[CoversClass(SqliteDialect::class)]
#[CoversClass(ColumnRenderer::class)]
#[CoversClass(ForeignKeyRenderer::class)]
#[CoversClass(IndexRenderer::class)]
#[CoversClass(NextValueExpressionRenderer::class)]
#[CoversClass(SchemaRenderer::class)]
#[CoversClass(SequenceRenderer::class)]
#[CoversClass(TableRenderer::class)]
#[CoversClass(UniqueKeyRenderer::class)]
#[CoversClass(ViewRenderer::class)]
#[CoversClass(BaseColumnRenderer::class)]
final class SqliteDdlTest extends TestCase
{
    #[DataProvider('typeProvider')]
    public function testEachTypeKeepsItsNameButJsonAndUuid(DataType $type, string $sqlite): void
    {
        $this->assertSame("`c` {$sqlite} NULL", Column::create('c', $type)->toSql(new SqliteDialect()));
    }

    /** @return array<string, array{DataType, string}> */
    public static function typeProvider(): array
    {
        $types = [];

        foreach (DataType::cases() as $type) {
            $types[$type->value] = [$type, match ($type) {
                DataType::Json, DataType::Uuid => 'TEXT',
                default => $type->value,
            }];
        }

        return $types;
    }

    public function testALengthStaysOnTheTypesThatKeepTheirName(): void
    {
        $dialect = new SqliteDialect();

        $this->assertSame('`c` VARCHAR(255) NULL', Column::create('c', DataType::VarChar)->length(255)->toSql($dialect));
        $this->assertSame('`c` TEXT NULL', Column::create('c', DataType::Uuid)->length(36)->toSql($dialect));
    }

    #[DataProvider('integerProvider')]
    public function testAutoIncrementIsAnIntegerPrimaryKey(DataType $type): void
    {
        $this->assertSame(
            '`id` INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT',
            Column::create('id', $type)->length(11)->autoIncrement()->primaryKey()->toSql(new SqliteDialect())
        );
    }

    /** @return array<string, array{DataType}> */
    public static function integerProvider(): array
    {
        return [
            'TINYINT' => [DataType::TinyInt],
            'SMALLINT' => [DataType::SmallInt],
            'MEDIUMINT' => [DataType::MediumInt],
            'INT' => [DataType::Int],
            'BIGINT' => [DataType::BigInt],
        ];
    }

    public function testAPrimaryKeyIsNotNull(): void
    {
        $this->assertSame('`code` CHAR(2) NOT NULL PRIMARY KEY', Column::create('code', DataType::Char)->length(2)->primaryKey()->toSql(new SqliteDialect()));
        $this->assertSame('`n` INT NULL', Column::create('n', DataType::Int)->toSql(new SqliteDialect()));
        $this->assertSame('`n` INT NOT NULL', Column::create('n', DataType::Int)->nullable(false)->toSql(new SqliteDialect()));
    }

    #[DataProvider('defaultProvider')]
    public function testADefaultThatIsNotALiteralGoesInParentheses(mixed $default, string $sql): void
    {
        $this->assertSame("`c` INT NULL DEFAULT {$sql}", Column::create('c', DataType::Int)->default($default)->toSql(new SqliteDialect()));
    }

    /** @return array<string, array{mixed, string}> */
    public static function defaultProvider(): array
    {
        return [
            'a number' => [0, '0'],
            'a string' => ["it's", "'it''s'"],
            'a boolean' => [true, '1'],
            'null' => [null, 'NULL'],
            'a value' => [Expression::val(7), '7'],
            'raw SQL' => [Expression::raw('CURRENT_TIMESTAMP'), '(CURRENT_TIMESTAMP)'],
            'a function' => [Expression::func('abs', Expression::val(-1)), '(ABS(-1))'],
        ];
    }

    /** @param Closure(): Table $table */
    #[DataProvider('keyProvider')]
    public function testATablesPrimaryKeyIsDeclaredInSqlitesTerms(Closure $table, string $definition): void
    {
        $this->assertSame("CREATE TABLE `t` ({$definition})", $table()->toSql(new SqliteDialect()));
    }

    /** @return array<string, array{Closure(): Table, string}> */
    public static function keyProvider(): array
    {
        $table = static fn (Column ...$columns): Table => Table::create('t')->columns(...$columns);
        $id = static fn (): Column => Column::create('id', DataType::Int);
        $n = static fn (): Column => Column::create('n', DataType::Int);

        return [
            'one auto-increment column' => [
                static fn (): Table => $table($n(), $id()->autoIncrement())->constraint(PrimaryKey::create('pk')->columns(['id'])),
                '`n` INT NULL, `id` INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT',
            ],
            'one auto-increment column, between other constraints' => [
                static fn (): Table => $table($id()->autoIncrement(), $n())
                    ->constraint(Check::create()->condition('n > 0'))
                    ->constraint(PrimaryKey::create()->columns(['id']))
                    ->constraint(UniqueKey::create('uq')->columns(['n'])),
                '`id` INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT, `n` INT NULL, CHECK (n > 0), CONSTRAINT `uq` UNIQUE (`n`)',
            ],
            'one column that does not auto-increment' => [
                static fn (): Table => $table($id(), $n())->constraint(PrimaryKey::create('pk')->columns(['id'])),
                '`id` INT NOT NULL, `n` INT NULL, CONSTRAINT `pk` PRIMARY KEY (`id`)',
            ],
            'two columns' => [
                static fn (): Table => $table($id(), $n())->constraint(PrimaryKey::create()->columns(['id', 'n'])),
                '`id` INT NOT NULL, `n` INT NOT NULL, PRIMARY KEY (`id`, `n`)',
            ],
            'a column the table does not have' => [
                static fn (): Table => $table($n())->constraint(PrimaryKey::create()->columns(['id'])),
                '`n` INT NULL, PRIMARY KEY (`id`)',
            ],
            'the column itself' => [static fn (): Table => $table($id()->autoIncrement()->primaryKey(), $n()), '`id` INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT, `n` INT NULL'],
        ];
    }

    public function testRenderingLeavesTheTableAsItWas(): void
    {
        $table = Table::create('t')->column(Column::create('id', DataType::Int)->autoIncrement())->constraint(PrimaryKey::create()->columns(['id']));
        $table->toSql(new SqliteDialect());

        $this->assertSame('CREATE TABLE `t` (`id` INT NULL AUTO_INCREMENT, PRIMARY KEY (`id`))', (string) $table);
    }

    /** @param Closure(): Table $table */
    #[DataProvider('alterProvider')]
    public function testTheOperationsSqliteHasRenderAlone(Closure $table, string $operation): void
    {
        $this->assertSame('ALTER TABLE `t` ' . $operation, $table()->toSql(new SqliteDialect()));
    }

    /** @return array<string, array{Closure(): Table, string}> */
    public static function alterProvider(): array
    {
        return [
            'ADD COLUMN' => [static fn (): Table => Table::alter('t')->addColumn(Column::create('c', DataType::Int)), 'ADD COLUMN `c` INT NULL'],
            'DROP COLUMN' => [static fn (): Table => Table::alter('t')->dropColumn('c'), 'DROP COLUMN `c`'],
            'RENAME COLUMN' => [static fn (): Table => Table::alter('t')->renameColumn('a', 'b'), 'RENAME COLUMN `a` TO `b`'],
            'RENAME TO' => [static fn (): Table => Table::alter('t')->renameTo('u'), 'RENAME TO `u`'],
        ];
    }

    public function testTruncateIsADelete(): void
    {
        $this->assertSame('DELETE FROM `t`', Table::truncate('t')->toSql(new SqliteDialect()));
        $this->assertSame('DELETE FROM `rep`.`t`', Table::truncate('rep.t')->continueIdentity()->toSql(new SqliteDialect()));
    }

    public function testAnIndexTakesTheSchemaOfItsTable(): void
    {
        $dialect = new SqliteDialect();

        $this->assertSame('CREATE INDEX `ix` ON `t` (`a`)', Index::create('ix')->table('t')->columns(['a'])->toSql($dialect));
        $this->assertSame('CREATE UNIQUE INDEX `rep`.`ix` ON `t` (`a`)', Index::create('ix')->table('rep.t')->columns(['a'])->unique()->toSql($dialect));
        $this->assertSame('DROP INDEX `ix`', Index::drop('ix')->table('t')->toSql($dialect));
        $this->assertSame('DROP INDEX IF EXISTS `rep`.`ix`', Index::drop('ix')->table('rep.t')->ifExists()->toSql($dialect));
    }

    public function testAnIndexNamedWithItsSchemaKeepsIt(): void
    {
        $dialect = new SqliteDialect();

        $this->assertSame('CREATE INDEX `rep`.`ix` ON `t` (`a`)', Index::create('rep.ix')->table('rep.t')->columns(['a'])->toSql($dialect));
        $this->assertSame('CREATE INDEX `rep`.`ix` ON `t` (`a`)', Index::create('rep.ix')->table('t')->columns(['a'])->toSql($dialect));
        $this->assertSame('DROP INDEX `rep`.`ix`', Index::drop('rep.ix')->table('rep.t')->toSql($dialect));
    }

    public function testRenderingLeavesTheIndexAsItWas(): void
    {
        $index = Index::create('ix')->table('rep.t')->columns(['a']);
        $index->toSql(new SqliteDialect());

        $this->assertSame('CREATE INDEX `ix` ON `rep`.`t` (`a`)', (string) $index);
    }

    public function testTheRestRendersAsTheDefaultDialectRendersIt(): void
    {
        $dialect = new SqliteDialect();
        $query = Select::create()->select('id')->from('t');

        $this->assertSame('DROP TABLE IF EXISTS `t`', Table::drop('t')->ifExists()->toSql($dialect));
        $this->assertSame('CREATE TEMPORARY VIEW IF NOT EXISTS `v` AS SELECT `id` FROM `t`', View::create('v')->temporary()->ifNotExists()->query($query)->toSql($dialect));
        $this->assertSame('DROP VIEW IF EXISTS `v`', View::drop('v')->ifExists()->toSql($dialect));
        $this->assertSame('CONSTRAINT `uq` UNIQUE (`a`)', UniqueKey::create('uq')->columns(['a'])->toSql($dialect));
        $this->assertSame(
            'CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `p` (`id`) ON DELETE SET DEFAULT',
            ForeignKey::create('fk')->columns(['a'])->references('p', ['id'])->onDelete(ForeignKeyAction::SET_DEFAULT)->toSql($dialect)
        );
    }

    /** @param Closure(Dialect): string $render */
    #[DataProvider('refusalProvider')]
    public function testWhatSqliteHasNoFormOfIsRefused(Closure $render, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        $render(new SqliteDialect());
    }

    /** @return array<string, array{Closure(Dialect): string, string}> */
    public static function refusalProvider(): array
    {
        $column = static fn (): Column => Column::create('id', DataType::Int);
        $alter = static fn (): Table => Table::alter('t');
        $index = static fn (): Index => Index::create('ix')->columns(['a']);
        $view = static fn (): View => View::create('v')->query(Select::create()->from('t'));
        $noSequence = 'SQLite has no sequences; use autoIncrement() on the primary key instead.';
        $noSchema = 'SQLite has no CREATE, ALTER or DROP SCHEMA; a schema there is a database opened with ATTACH DATABASE.';
        $noIndex = 'SQLite has no index inside CREATE or ALTER TABLE; create ix with Index::create() instead.';
        $oneOperation = 'SQLite takes one operation per ALTER TABLE; give each a Table::alter() of its own.';
        $noOperation = 'SQLite has no ALTER TABLE ... %s; build a new table and copy the rows instead.';
        $notTheKey = 'SQLite auto-increments only an integer column that is the whole primary key, which id is not.';
        $noCascade = 'SQLite %s does not support CASCADE / RESTRICT.';

        return [
            'autoIncrement() on a column that is no key' => [static fn (Dialect $d): string => $column()->autoIncrement()->toSql($d), $notTheKey],
            'autoIncrement() on a key that is not an integer' => [
                static fn (Dialect $d): string => Column::create('id', DataType::VarChar)->autoIncrement()->primaryKey()->toSql($d),
                $notTheKey,
            ],
            'autoIncrement() on half of a key' => [
                static fn (Dialect $d): string => Table::create('t')->columns($column()->autoIncrement(), Column::create('n', DataType::Int))
                    ->constraint(PrimaryKey::create()->columns(['id', 'n']))->toSql($d),
                $notTheKey,
            ],
            'autoIncrement() beside a key on another column' => [
                static fn (Dialect $d): string => Table::create('t')->columns($column()->autoIncrement(), Column::create('n', DataType::Int))
                    ->constraint(PrimaryKey::create()->columns(['n']))->toSql($d),
                $notTheKey,
            ],
            'autoIncrement() beside a default' => [
                static fn (Dialect $d): string => $column()->autoIncrement()->primaryKey()->default(5)->toSql($d),
                'SQLite ignores the DEFAULT of an auto-increment column; drop autoIncrement() or the default of id.',
            ],
            'a sequence as a default' => [static fn (Dialect $d): string => $column()->sequence(Sequence::create('s'))->toSql($d), $noSequence],
            'CREATE SEQUENCE' => [static fn (Dialect $d): string => Sequence::create('s')->toSql($d), $noSequence],
            'DROP SEQUENCE' => [static fn (Dialect $d): string => Sequence::drop('s')->toSql($d), $noSequence],
            'CREATE SCHEMA' => [static fn (Dialect $d): string => Schema::create('s')->toSql($d), $noSchema],
            'ALTER SCHEMA' => [static fn (Dialect $d): string => Schema::alter('s')->renameTo('u')->toSql($d), $noSchema],
            'DROP SCHEMA' => [static fn (Dialect $d): string => Schema::drop('s')->toSql($d), $noSchema],
            'an index inside CREATE TABLE' => [static fn (Dialect $d): string => Table::create('t')->column($column())->index($index())->toSql($d), $noIndex],
            'an index inside ALTER TABLE' => [static fn (Dialect $d): string => $alter()->index($index())->toSql($d), $noIndex],
            'two operations' => [static fn (Dialect $d): string => $alter()->dropColumn('a')->dropColumn('b')->toSql($d), $oneOperation],
            'MODIFY COLUMN' => [static fn (Dialect $d): string => $alter()->modifyColumn($column())->toSql($d), sprintf($noOperation, 'MODIFY COLUMN')],
            'ADD CONSTRAINT' => [static fn (Dialect $d): string => $alter()->constraint(UniqueKey::create('uq')->columns(['a']))->toSql($d), sprintf($noOperation, 'ADD CONSTRAINT')],
            'DROP CONSTRAINT' => [static fn (Dialect $d): string => $alter()->dropConstraint('uq')->toSql($d), sprintf($noOperation, 'DROP CONSTRAINT')],
            'ADD COLUMN with a primary key' => [
                static fn (Dialect $d): string => $alter()->addColumn($column()->primaryKey())->toSql($d),
                'SQLite cannot add a primary key to a table; declare id in CREATE TABLE.',
            ],
            'RENAME TO with a schema' => [
                static fn (Dialect $d): string => $alter()->renameTo('rep.u')->toSql($d),
                'SQLite renames a table inside its own database; name rep.u without the schema.',
            ],
            'DROP TABLE CASCADE' => [static fn (Dialect $d): string => Table::drop('t')->cascade()->toSql($d), sprintf($noCascade, 'DROP TABLE')],
            'DROP TABLE RESTRICT' => [static fn (Dialect $d): string => Table::drop('t')->restrict()->toSql($d), sprintf($noCascade, 'DROP TABLE')],
            'TRUNCATE RESTART IDENTITY' => [
                static fn (Dialect $d): string => Table::truncate('t')->restartIdentity()->toSql($d),
                'SQLite empties a table with DELETE, which does not support RESTART IDENTITY; delete its row from sqlite_sequence as well.',
            ],
            'TRUNCATE CASCADE' => [static fn (Dialect $d): string => Table::truncate('t')->cascade()->toSql($d), sprintf($noCascade, 'empties a table with DELETE, which')],
            'TRUNCATE RESTRICT' => [static fn (Dialect $d): string => Table::truncate('t')->restrict()->toSql($d), sprintf($noCascade, 'empties a table with DELETE, which')],
            'DROP INDEX CASCADE' => [static fn (Dialect $d): string => Index::drop('ix')->cascade()->toSql($d), 'SQLite DROP INDEX does not support CASCADE.'],
            'an index in another schema than its table' => [
                static fn (Dialect $d): string => Index::create('main.ix')->table('rep.t')->columns(['a'])->toSql($d),
                "SQLite keeps an index in its table's database, so main.ix cannot index rep.t.",
            ],
            'dropping an index in another schema than its table' => [
                static fn (Dialect $d): string => Index::drop('main.ix')->table('rep.t')->toSql($d),
                "SQLite keeps an index in its table's database, so main.ix cannot index rep.t.",
            ],
            'CREATE OR REPLACE VIEW' => [
                static fn (Dialect $d): string => $view()->orReplace()->toSql($d),
                'SQLite does not support CREATE OR REPLACE VIEW; drop the view first, or use ifNotExists().',
            ],
            'WITH CHECK OPTION' => [static fn (Dialect $d): string => $view()->withCheckOption()->toSql($d), 'SQLite does not support WITH CHECK OPTION, as its views are read-only.'],
            'DROP VIEW CASCADE' => [static fn (Dialect $d): string => View::drop('v')->cascade()->toSql($d), sprintf($noCascade, 'DROP VIEW')],
            'DROP VIEW RESTRICT' => [static fn (Dialect $d): string => View::drop('v')->restrict()->toSql($d), sprintf($noCascade, 'DROP VIEW')],
            'NULLS DISTINCT' => [
                static fn (Dialect $d): string => UniqueKey::create('uq')->columns(['a'])->nullsDistinct()->toSql($d),
                'SQLite does not support NULLS [NOT] DISTINCT on UNIQUE constraints.',
            ],
            'NULLS NOT DISTINCT' => [
                static fn (Dialect $d): string => UniqueKey::create('uq')->columns(['a'])->nullsNotDistinct()->toSql($d),
                'SQLite does not support NULLS [NOT] DISTINCT on UNIQUE constraints.',
            ],
            'a foreign key to another schema' => [
                static fn (Dialect $d): string => ForeignKey::create('fk')->columns(['a'])->references('rep.p', ['id'])->toSql($d),
                'SQLite keeps a foreign key inside one database; name rep.p without the schema.',
            ],
        ];
    }
}
