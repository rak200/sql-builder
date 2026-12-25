<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\AlterAlgorithm;
use Rak200\SqlBuilder\Ddl\Enum\AlterLock;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ColumnRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\IndexRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ViewRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * DDL in MariaDB's own terms: how it spells a sequence's options, and what it has no form of.
 *
 * Each form, and each statement a refusal stands for, was executed against MariaDB 11.8 and 13.1
 * when it was written (#111, #112, #113, #114, #115), and each part of an index, of a generated
 * column and of a comment against 10.4 to 13.1 (#86, #90, #91).
 *
 * @internal
 */
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(ColumnRenderer::class)]
#[CoversClass(ForeignKeyRenderer::class)]
#[CoversClass(IndexRenderer::class)]
#[CoversClass(SequenceRenderer::class)]
#[CoversClass(TableRenderer::class)]
#[CoversClass(ViewRenderer::class)]
final class MariaDbDdlTest extends TestCase
{
    private const string SET_DEFAULT = 'MariaDB does not support SET DEFAULT on a foreign key; it would run it as RESTRICT.';

    private const string DROP_SEQUENCE = 'MariaDB DROP SEQUENCE does not support CASCADE / RESTRICT.';

    private const string BEYOND_BMP = 'MariaDB keeps a comment in utf8mb3, which has no character beyond U+FFFF, such as an emoji; drop it from the comment of ';

    /** @param Closure(): string $render */
    #[DataProvider('renderedProvider')]
    public function testWhatMariaDbAcceptsRenders(Closure $render, string $sql): void
    {
        $this->assertSame($sql, $render());
    }

    /** @return array<string, array{Closure(): string, string}> */
    public static function renderedProvider(): array
    {
        $view = static fn (): View => View::create('v')->query(Select::create()->select('id')->from('t'));
        $index = static fn (): Index => Index::create('i')->table('t');

        return [
            'no cache and no cycle, on CREATE' => [
                static fn (): string => Sequence::create('s')->noCache()->noCycle()->toSql(new MariaDbDialect()),
                'CREATE SEQUENCE `s` NOCACHE NOCYCLE',
            ],
            'no cache and no cycle, on ALTER' => [
                static fn (): string => Sequence::alter('s')->noCache()->noCycle()->toSql(new MariaDb105Dialect()),
                'ALTER SEQUENCE `s` NOCACHE NOCYCLE',
            ],
            'the other sequence options' => [
                static fn (): string => Sequence::create('s')->noMinValue()->noMaxValue()->cache(10)->cycle()->toSql(new MariaDbDialect()),
                'CREATE SEQUENCE `s` NO MINVALUE NO MAXVALUE CACHE 10 CYCLE',
            ],
            'DROP SEQUENCE' => [
                static fn (): string => Sequence::drop('s')->ifExists()->toSql(new MariaDbDialect()),
                'DROP SEQUENCE IF EXISTS `s`',
            ],
            'CREATE VIEW' => [
                static fn (): string => $view()->toSql(new MariaDbDialect()),
                'CREATE VIEW `v` AS SELECT `id` FROM `t`',
            ],
            'CREATE OR REPLACE VIEW' => [
                static fn (): string => $view()->orReplace()->toSql(new MariaDbDialect()),
                'CREATE OR REPLACE VIEW `v` AS SELECT `id` FROM `t`',
            ],
            'a primary key left nullable' => [
                static fn (): string => Table::create('t')->column(Column::create('id', DataType::Uuid)->primaryKey())->toSql(new MariaDbDialect()),
                'CREATE TABLE `t` (`id` BINARY(16) NOT NULL PRIMARY KEY)',
            ],
            'an auto-increment primary key left nullable, through MODIFY COLUMN' => [
                static fn (): string => Table::alter('t')->modifyColumn(Column::create('id', DataType::Int)->autoIncrement()->primaryKey())->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` MODIFY COLUMN `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY',
            ],
            'a rename beside another operation' => [
                static fn (): string => Table::alter('t')->dropColumn('a')->renameColumn('b', 'c')->toSql(new MariaDbDialect('10.5')),
                'ALTER TABLE `t` DROP COLUMN `a`, RENAME COLUMN `b` TO `c`',
            ],
            'a descending key, from 10.8' => [
                static fn (): string => $index()->columns(['a', new Order('b', Direction::DESC)])->toSql(new MariaDbDialect('10.8')),
                'CREATE INDEX `i` ON `t` (`a`, `b` DESC)',
            ],
            'an ascending key, in every version' => [
                static fn (): string => $index()->columns([new Order('a'), new Order(Expr::ref('b'))])->toSql(new MariaDbDialect()),
                'CREATE INDEX `i` ON `t` (`a` ASC, `b` ASC)',
            ],
            'a column as an expression' => [
                static fn (): string => $index()->columns([Expr::ref('a'), Expr::col('b', 'x')])->toSql(new MariaDbDialect()),
                'CREATE INDEX `i` ON `t` (`a`, `b`)',
            ],
            'a B-tree, after the keys' => [
                static fn (): string => $index()->columns(['a'])->using(IndexMethod::BTree)->toSql(new MariaDbDialect()),
                'CREATE INDEX `i` ON `t` (`a`) USING BTREE',
            ],
            'every part MariaDB takes, built while the table takes writes' => [
                static fn (): string => $index()->columns(['a'])->unique()->ifNotExists()->using(IndexMethod::BTree)->concurrently()->toSql(new MariaDbDialect()),
                'CREATE UNIQUE INDEX IF NOT EXISTS `i` ON `t` (`a`) USING BTREE LOCK=NONE',
            ],
            'a concurrent drop, as ALTER TABLE' => [
                static fn (): string => Index::drop('i')->table('rep.t')->concurrently()->toSql(new MariaDbDialect()),
                'ALTER TABLE `rep_t` DROP INDEX `i`, LOCK=NONE',
            ],
            'a concurrent drop of an index that may be gone' => [
                static fn (): string => Index::drop('i')->table('t')->ifExists()->concurrently()->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` DROP INDEX IF EXISTS `i`, LOCK=NONE',
            ],
            'an index inside its table, with no LOCK=NONE' => [
                static fn (): string => Table::create('t')->column(Column::create('a', DataType::Int))
                    ->index(Index::create('i')->columns([new Order('a', Direction::DESC)])->using(IndexMethod::BTree)->concurrently())
                    ->toSql(new MariaDbDialect('11.8')),
                'CREATE TABLE `t` (`a` INT NULL, INDEX `i` (`a` DESC) USING BTREE)',
            ],
            'an index added concurrently by ALTER TABLE' => [
                static fn (): string => Table::alter('t')->index(Index::create('i')->columns(['a'])->using(IndexMethod::BTree)->concurrently())->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` ADD INDEX `i` (`a`) USING BTREE, LOCK=NONE',
            ],
            'a written column, with its nullability' => [
                static fn (): string => Column::create('a', DataType::Int)->toSql(new MariaDbDialect()) . ', ' . Column::create('b', DataType::Int)->nullable(false)->toSql(new MariaDbDialect()),
                '`a` INT NULL, `b` INT NOT NULL',
            ],
            'a JSONB with a length, which the server is left to reject' => [
                static fn (): string => Column::create('a', DataType::Jsonb)->length(5)->toSql(new MariaDbDialect()),
                '`a` JSON(5) NULL',
            ],
            'a virtual generated column, without NULL' => [
                static fn (): string => Column::create('b', DataType::Int)->generatedAs(Expr::add('a', 1))->toSql(new MariaDbDialect()),
                '`b` INT GENERATED ALWAYS AS ((`a` + 1)) VIRTUAL',
            ],
            'a stored generated column, without NULL' => [
                static fn (): string => Column::create('b', DataType::Int)->generatedAs(Expr::add('a', 1), stored: true)->toSql(new MariaDbDialect()),
                '`b` INT GENERATED ALWAYS AS ((`a` + 1)) STORED',
            ],
            'a generated column added, and indexed as an expression' => [
                static fn (): string => Table::alter('users')
                    ->addColumn(Column::create('email_lower', DataType::VarChar)->length(255)->generatedAs(Expr::func('LOWER', 'email')))
                    ->index(Index::create('ux_email_lower')->columns(['email_lower'])->unique())
                    ->toSql(new MariaDbDialect()),
                'ALTER TABLE `users` ADD COLUMN `email_lower` VARCHAR(255) GENERATED ALWAYS AS (LOWER(`email`)) VIRTUAL, ADD UNIQUE INDEX `ux_email_lower` (`email_lower`)',
            ],
            "a generated column's expression changed" => [
                static fn (): string => Table::alter('t')->modifyColumn(Column::create('b', DataType::BigInt)->generatedAs(Expr::add('a', 2), stored: true))->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` MODIFY COLUMN `b` BIGINT GENERATED ALWAYS AS ((`a` + 2)) STORED',
            ],
            'a column comment of 1024 characters' => [
                static fn (): string => Column::create('a', DataType::Int)->comment(str_repeat('é', 1024))->toSql(new MariaDbDialect()),
                "`a` INT NULL COMMENT '" . str_repeat('é', 1024) . "'",
            ],
            'a table comment of 2048 characters' => [
                static fn (): string => Table::create('t')->column(Column::create('a', DataType::Int))->comment(str_repeat('é', 2048))->toSql(new MariaDbDialect()),
                "CREATE TABLE `t` (`a` INT NULL) COMMENT '" . str_repeat('é', 2048) . "'",
            ],
            'a comment of the last characters before U+10000' => [
                static fn (): string => Table::create('t')->column(Column::create('a', DataType::Int)->comment("\u{FFFF}"))->comment("\u{FFFF}")->toSql(new MariaDbDialect()),
                "CREATE TABLE `t` (`a` INT NULL COMMENT '\u{FFFF}') COMMENT '\u{FFFF}'",
            ],
            'comments changed beside a rename' => [
                static fn (): string => Table::alter('t')
                    ->renameColumn('c', 'd')
                    ->comment('x')
                    ->addColumn(Column::create('b', DataType::Int)->comment('b'))
                    ->modifyColumn(Column::create('a', DataType::BigInt)->comment(''))
                    ->toSql(new MariaDbDialect('10.5')),
                "ALTER TABLE `t` RENAME COLUMN `c` TO `d`, COMMENT 'x', ADD COLUMN `b` INT NULL COMMENT 'b', MODIFY COLUMN `a` BIGINT NULL COMMENT ''",
            ],
            'comments, in one statement' => [
                static fn (): string => implode('; ', Table::create('t')->column(Column::create('a', DataType::Int)->comment('a'))->comment('t')->toStatements(new MariaDbDialect())),
                "CREATE TABLE `t` (`a` INT NULL COMMENT 'a') COMMENT 't'",
            ],
            'a primary key dropped by its definition, which MariaDB names PRIMARY' => [
                static fn (): string => Table::alter('t')->dropConstraint(PrimaryKey::create('pk')->columns(['id']))->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` DROP PRIMARY KEY',
            ],
            'a primary key added, reversed' => [
                static fn (): string => Table::alter('t')->constraint(PrimaryKey::create('pk')->columns(['id']))->reverse()->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` DROP PRIMARY KEY',
            ],
            'a foreign key dropped by its definition, which DROP CONSTRAINT may keep' => [
                static fn (): string => Table::alter('t')->dropConstraint(ForeignKey::create('fk')->columns(['a'])->references('p', ['id']))->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` DROP FOREIGN KEY `fk`',
            ],
            'a primary key and a foreign key added, which stay additions' => [
                static fn (): string => Table::alter('t')
                    ->constraint(PrimaryKey::create('pk')->columns(['id']))
                    ->constraint(ForeignKey::create('fk')->columns(['a'])->references('p', ['id']))
                    ->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` ADD CONSTRAINT `pk` PRIMARY KEY (`id`), ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `p` (`id`)',
            ],
            'a foreign key added beside a primary key, reversed' => [
                static fn (): string => Table::alter('t')
                    ->constraint(PrimaryKey::create('pk')->columns(['id']))
                    ->constraint(ForeignKey::create('fk')->columns(['a'])->references('p', ['id']))
                    ->reverse()
                    ->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` DROP FOREIGN KEY `fk`, DROP PRIMARY KEY',
            ],
            'a foreign key replaced by another in one statement, which DROP CONSTRAINT would keep' => [
                static fn (): string => Table::alter('t')
                    ->dropConstraint(ForeignKey::create('fk')->columns(['a'])->references('p', ['id']))
                    ->constraint(ForeignKey::create('fk2')->columns(['a'])->references('p', ['id'])->onUpdate(ForeignKeyAction::CASCADE))
                    ->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` DROP FOREIGN KEY `fk`, ADD CONSTRAINT `fk2` FOREIGN KEY (`a`) REFERENCES `p` (`id`) ON UPDATE CASCADE',
            ],
            'a foreign key replaced by another, reversed' => [
                static fn (): string => Table::alter('t')
                    ->dropConstraint(ForeignKey::create('fk')->columns(['a'])->references('p', ['id']))
                    ->constraint(ForeignKey::create('fk2')->columns(['a'])->references('p', ['id'])->onUpdate(ForeignKeyAction::CASCADE))
                    ->reverse()
                    ->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` DROP FOREIGN KEY `fk2`, ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `p` (`id`)',
            ],
            'another constraint dropped by its definition' => [
                static fn (): string => Table::alter('t')->dropConstraint(UniqueKey::create('uq')->columns(['a']))->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` DROP CONSTRAINT `uq`',
            ],
            'a constraint dropped by name, which may be the primary key' => [
                static fn (): string => Table::alter('t')->dropConstraint('pk')->toSql(new MariaDbDialect()),
                'ALTER TABLE `t` DROP CONSTRAINT `pk`',
            ],
            'an index dropped among the operations, concurrently' => [
                static fn (): string => Table::alter('rep.t')
                    ->dropIndex(Index::drop('ix')->ifExists()->concurrently())
                    ->addColumn(Column::create('b', DataType::Int))
                    ->toSql(new MariaDbDialect()),
                'ALTER TABLE `rep_t` DROP INDEX IF EXISTS `ix`, ADD COLUMN `b` INT NULL, LOCK=NONE',
            ],
        ];
    }

    /**
     * What MariaDB refuses in one ALTER TABLE beside an operation before it starts the next ALTER
     * TABLE, which the operations after it join: a change to a column, or its drop, beside its rename,
     * by either name and in either order, and a constraint added by the name of a foreign key dropped:
     * a CHECK on every version, and another foreign key before 12.1, or where the drop gives the name
     * alone (#205). A CHECK after a drop by its name stays beside it, as one changed that way does. Every
     * other operation joins the one before it, but a rename of the table (#163). That one comes after them
     * all, wherever it was queued, in an ALTER TABLE of its own, so the others name the table as it was, a
     * foreign key on the table itself included.
     *
     * @param Closure(): Table $table
     * @param list<string>     $statements
     */
    #[DataProvider('apartProvider')]
    public function testWhatMariaDbTakesOnlyApartStartsTheNextAlterTable(Closure $table, MariaDbDialect $dialect, array $statements): void
    {
        $this->assertSame($statements, $table()->toStatements($dialect));
    }

    /** @return array<string, array{Closure(): Table, MariaDbDialect, list<string>}> */
    public static function apartProvider(): array
    {
        $key = static fn (string $name = 'fk'): ForeignKey => ForeignKey::create($name)->columns(['a'])->references('r', ['id']);
        $big = static fn (string $name): Column => Column::create($name, DataType::BigInt);
        $cascade = 'ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `r` (`id`) ON DELETE CASCADE';
        $check = static fn (): Check => Check::create('fk')->condition('a > 0');

        return [
            'a change to a renamed column, by its new name' => [
                static fn (): Table => Table::alter('t')->renameColumn('a', 'b')->modifyColumn($big('b'))->addColumn($big('c')),
                new MariaDbDialect('10.5'),
                ['ALTER TABLE `t` RENAME COLUMN `a` TO `b`', 'ALTER TABLE `t` MODIFY COLUMN `b` BIGINT NULL, ADD COLUMN `c` BIGINT NULL'],
            ],
            'a change to a renamed column, by its old name' => [
                static fn (): Table => Table::alter('t')->renameColumn('a', 'b')->modifyColumn($big('a')),
                new MariaDbDialect('10.5'),
                ['ALTER TABLE `t` RENAME COLUMN `a` TO `b`', 'ALTER TABLE `t` MODIFY COLUMN `a` BIGINT NULL'],
            ],
            'a rename of a changed column' => [
                static fn (): Table => Table::alter('t')->modifyColumn($big('b'))->renameColumn('b', 'a'),
                new MariaDbDialect('10.5'),
                ['ALTER TABLE `t` MODIFY COLUMN `b` BIGINT NULL', 'ALTER TABLE `t` RENAME COLUMN `b` TO `a`'],
            ],
            'the drop of a renamed column, by either name' => [
                static fn (): Table => Table::alter('t')->renameColumn('a', 'b')->dropColumn('b')->renameColumn('c', 'd')->dropColumn('c'),
                new MariaDbDialect('10.5'),
                ['ALTER TABLE `t` RENAME COLUMN `a` TO `b`', 'ALTER TABLE `t` DROP COLUMN `b`, RENAME COLUMN `c` TO `d`', 'ALTER TABLE `t` DROP COLUMN `c`'],
            ],
            'a change to another column beside a rename' => [
                static fn (): Table => Table::alter('t')->renameColumn('a', 'b')->modifyColumn($big('c'))->dropColumn('d')->addColumn($big('a')),
                new MariaDbDialect('10.5'),
                ['ALTER TABLE `t` RENAME COLUMN `a` TO `b`, MODIFY COLUMN `c` BIGINT NULL, DROP COLUMN `d`, ADD COLUMN `a` BIGINT NULL'],
            ],
            'a foreign key added again, without a version' => [
                static fn (): Table => Table::alter('t')->dropConstraint($key())->constraint($key()->onDelete(ForeignKeyAction::CASCADE)),
                new MariaDbDialect(),
                ['ALTER TABLE `t` DROP FOREIGN KEY `fk`', "ALTER TABLE `t` {$cascade}"],
            ],
            'a foreign key added again after a drop by its name, on 12.0' => [
                static fn (): Table => Table::alter('t')->dropConstraint('fk')->addColumn($big('b'))->constraint($key()->onDelete(ForeignKeyAction::CASCADE)),
                new MariaDbDialect('12.0'),
                ['ALTER TABLE `t` DROP CONSTRAINT `fk`, ADD COLUMN `b` BIGINT NULL', "ALTER TABLE `t` {$cascade}"],
            ],
            'a foreign key added again, from 12.1' => [
                static fn (): Table => Table::alter('t')->dropConstraint($key())->constraint($key()->onDelete(ForeignKeyAction::CASCADE)),
                new MariaDbDialect('12.1'),
                ["ALTER TABLE `t` DROP FOREIGN KEY `fk`, {$cascade}"],
            ],
            'a foreign key added again after a drop by its name, on 13.1' => [
                static fn (): Table => Table::alter('t')->dropConstraint('fk')->constraint($key()->onDelete(ForeignKeyAction::CASCADE)),
                new MariaDbDialect('13.1'),
                ['ALTER TABLE `t` DROP CONSTRAINT `fk`', "ALTER TABLE `t` {$cascade}"],
            ],
            'a foreign key added by the name of a CHECK dropped, on 12.0' => [
                static fn (): Table => Table::alter('t')->dropConstraint($check())->constraint($key()->onDelete(ForeignKeyAction::CASCADE)),
                new MariaDbDialect('12.0'),
                ["ALTER TABLE `t` DROP CONSTRAINT `fk`, {$cascade}"],
            ],
            'a CHECK added by the name of a foreign key dropped' => [
                static fn (): Table => Table::alter('t')->dropConstraint($key())->constraint($check())->addColumn($big('b')),
                new MariaDbDialect('13.1'),
                ['ALTER TABLE `t` DROP FOREIGN KEY `fk`', 'ALTER TABLE `t` ADD CONSTRAINT `fk` CHECK (a > 0), ADD COLUMN `b` BIGINT NULL'],
            ],
            'a CHECK added after a drop by its name' => [
                static fn (): Table => Table::alter('t')->dropConstraint('ck')->constraint(Check::create('ck')->condition('a > 1')),
                new MariaDbDialect(),
                ['ALTER TABLE `t` DROP CONSTRAINT `ck`, ADD CONSTRAINT `ck` CHECK (a > 1)'],
            ],
            'a constraint written by hand after the drop of a foreign key' => [
                static fn (): Table => Table::alter('t')->dropConstraint($key())->constraint(Expr::raw('CONSTRAINT `fk` CHECK (a > 0)')),
                new MariaDbDialect(),
                ['ALTER TABLE `t` DROP FOREIGN KEY `fk`, ADD CONSTRAINT `fk` CHECK (a > 0)'],
            ],
            'a UNIQUE added by the name of a foreign key dropped, or a CHECK by another' => [
                static fn (): Table => Table::alter('t')->dropConstraint($key())->constraint(UniqueKey::create('fk')->columns(['a']))->constraint(Check::create('ck')->condition('a > 0')),
                new MariaDbDialect('13.1'),
                ['ALTER TABLE `t` DROP FOREIGN KEY `fk`, ADD CONSTRAINT `fk` UNIQUE (`a`), ADD CONSTRAINT `ck` CHECK (a > 0)'],
            ],
            'a foreign key added by another name' => [
                static fn (): Table => Table::alter('t')->dropConstraint($key())->constraint($key('fk2')),
                new MariaDbDialect('11.8'),
                ['ALTER TABLE `t` DROP FOREIGN KEY `fk`, ADD CONSTRAINT `fk2` FOREIGN KEY (`a`) REFERENCES `r` (`id`)'],
            ],
            'another constraint added again, or a foreign key added by the name of a column dropped' => [
                static fn (): Table => Table::alter('t')->dropConstraint(Check::create('ck')->condition('a > 0'))->constraint(Check::create('ck')->condition('a > 1'))
                    ->dropColumn('fk')->constraint($key()),
                new MariaDbDialect('11.8'),
                ['ALTER TABLE `t` DROP CONSTRAINT `ck`, ADD CONSTRAINT `ck` CHECK (a > 1), DROP COLUMN `fk`, ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `r` (`id`)'],
            ],
            'a rename of the table alone' => [
                static fn (): Table => Table::alter('t')->renameTo('u'),
                new MariaDbDialect(),
                ['ALTER TABLE `t` RENAME TO `u`'],
            ],
            'a rename of the table after the other operations' => [
                static fn (): Table => Table::alter('t')->modifyColumn($big('b'))->dropColumn('c')->renameTo('u'),
                new MariaDbDialect(),
                ['ALTER TABLE `t` MODIFY COLUMN `b` BIGINT NULL, DROP COLUMN `c`', 'ALTER TABLE `t` RENAME TO `u`'],
            ],
            'a rename of the table before the other operations, one of them an index that names it' => [
                static fn (): Table => Table::alter('t')->renameTo('u')->modifyColumn($big('b'))->index(Index::create('ix')->table('t')->columns(['b'])->concurrently()),
                new MariaDb105Dialect('13.1'),
                ['ALTER TABLE `t` MODIFY COLUMN `b` BIGINT NULL, ADD INDEX `ix` (`b`), LOCK=NONE', 'ALTER TABLE `t` RENAME TO `u`'],
            ],
            'a lock and an algorithm, which each statement carries' => [
                static fn (): Table => Table::alter('t')->renameTo('u')->renameColumn('a', 'b')->modifyColumn($big('b'))->lock(AlterLock::Exclusive)->algorithm(AlterAlgorithm::Inplace),
                new MariaDbDialect('11.8'),
                [
                    'ALTER TABLE `t` RENAME COLUMN `a` TO `b`, ALGORITHM=INPLACE, LOCK=EXCLUSIVE',
                    'ALTER TABLE `t` MODIFY COLUMN `b` BIGINT NULL, ALGORITHM=INPLACE, LOCK=EXCLUSIVE',
                    'ALTER TABLE `t` RENAME TO `u`, ALGORITHM=INPLACE, LOCK=EXCLUSIVE',
                ],
            ],
            'a rename of the table under the lock MariaDB chooses' => [
                static fn (): Table => Table::alter('t')->renameTo('u')->lock(AlterLock::Default),
                new MariaDb105Dialect(),
                ['ALTER TABLE `t` RENAME TO `u`, LOCK=DEFAULT'],
            ],
            'constraints dropped by their definitions as the table is copied' => [
                static fn (): Table => Table::alter('t')->dropConstraint($key())->dropConstraint(Check::create('ck')->condition('a > 0'))
                    ->dropConstraint(PrimaryKey::create('pk')->columns(['id']))->algorithm(AlterAlgorithm::Copy),
                new MariaDbDialect(),
                ['ALTER TABLE `t` DROP FOREIGN KEY `fk`, DROP CONSTRAINT `ck`, DROP PRIMARY KEY, ALGORITHM=COPY'],
            ],
            'a constraint dropped by its name where nothing says to copy the table' => [
                static fn (): Table => Table::alter('t')->dropConstraint('fk')->algorithm(AlterAlgorithm::Inplace),
                new MariaDbDialect(),
                ['ALTER TABLE `t` DROP CONSTRAINT `fk`, ALGORITHM=INPLACE'],
            ],
            'a rename of the table between two drops and what replaces them, which stay in one statement' => [
                static fn (): Table => Table::alter('t')->dropIndex('ix')->dropConstraint(PrimaryKey::create('pk')->columns(['id']))
                    ->renameTo('u')
                    ->constraint(PrimaryKey::create('pk')->columns(['id', 'b']))->index(Index::create('ix')->columns(['a', 'b'])),
                new MariaDbDialect('11.8'),
                ['ALTER TABLE `t` DROP INDEX `ix`, DROP PRIMARY KEY, ADD CONSTRAINT `pk` PRIMARY KEY (`id`, `b`), ADD INDEX `ix` (`a`, `b`)', 'ALTER TABLE `t` RENAME TO `u`'],
            ],
            'a rename of the table between a rename of a column and a change to it' => [
                static fn (): Table => Table::alter('t')->renameColumn('a', 'b')->renameTo('u')->modifyColumn($big('b')),
                new MariaDbDialect('13.1'),
                ['ALTER TABLE `t` RENAME COLUMN `a` TO `b`', 'ALTER TABLE `t` MODIFY COLUMN `b` BIGINT NULL', 'ALTER TABLE `t` RENAME TO `u`'],
            ],
            'a table renamed twice, with a foreign key on itself between and after' => [
                static fn (): Table => Table::alter('t')->renameTo('u')->constraint($key()->references('u', ['id']))->renameTo('v')->constraint($key('fk2')->references('v', ['id'])),
                new MariaDbDialect(),
                [
                    'ALTER TABLE `t` ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `t` (`id`), ADD CONSTRAINT `fk2` FOREIGN KEY (`a`) REFERENCES `t` (`id`)',
                    'ALTER TABLE `t` RENAME TO `v`',
                ],
            ],
            'foreign keys on the table itself by either name, and on another, in a schema' => [
                static fn (): Table => Table::alter('rep.t')
                    ->constraint($key('fk_old')->references('rep.t', ['id']))
                    ->renameTo('rep.u')
                    ->constraint($key('fk_new')->references('rep.u', ['id', 'b'])->onDelete(ForeignKeyAction::CASCADE)->onUpdate(ForeignKeyAction::SET_NULL))
                    ->constraint($key()),
                new MariaDbDialect(),
                [
                    'ALTER TABLE `rep_t` ADD CONSTRAINT `fk_old` FOREIGN KEY (`a`) REFERENCES `rep_t` (`id`), '
                    . 'ADD CONSTRAINT `fk_new` FOREIGN KEY (`a`) REFERENCES `rep_t` (`id`, `b`) ON DELETE CASCADE ON UPDATE SET NULL, '
                    . 'ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `r` (`id`)',
                    'ALTER TABLE `rep_t` RENAME TO `rep_u`',
                ],
            ],
            'a table in a schema, renamed by a name without one, and a foreign key on itself' => [
                static fn (): Table => Table::alter('rep.t')->renameTo('u')->addColumn(Column::create('b', DataType::Int))->constraint($key()->references('rep.u', ['id'])),
                new MariaDbDialect(),
                [
                    'ALTER TABLE `rep_t` ADD COLUMN `b` INT NULL, ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `rep_t` (`id`)',
                    'ALTER TABLE `rep_t` RENAME TO `rep_u`',
                ],
            ],
            'where a schema is a database, a foreign key on the table itself by its name alone, and one on another table of that name' => [
                static fn (): Table => Table::alter('rep.t')->renameTo('u')->constraint($key()->references('u', ['id']))->constraint($key('fk2')->references('app.u', ['id'])),
                new MariaDbDialect(schemas: SchemaNames::Database),
                [
                    'ALTER TABLE `rep`.`t` ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `rep`.`t` (`id`), ADD CONSTRAINT `fk2` FOREIGN KEY (`a`) REFERENCES `app`.`u` (`id`)',
                    'ALTER TABLE `rep`.`t` RENAME TO `rep`.`u`',
                ],
            ],
            'where a schema is a prefix, a foreign key on a table with the new name and no schema' => [
                static fn (): Table => Table::alter('rep.t')->renameTo('u')->constraint($key()->references('u', ['id'])),
                new MariaDbDialect(),
                ['ALTER TABLE `rep_t` ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `u` (`id`)', 'ALTER TABLE `rep_t` RENAME TO `rep_u`'],
            ],
            'a table renamed into another schema and then within it' => [
                static fn (): Table => Table::alter('rep.t')->renameTo('arch.u')->dropColumn('a')->renameTo('v'),
                new MariaDbDialect(),
                ['ALTER TABLE `rep_t` DROP COLUMN `a`', 'ALTER TABLE `rep_t` RENAME TO `arch_v`'],
            ],
            'a foreign key on the table itself, dropped after its rename' => [
                static fn (): Table => Table::alter('t')->renameTo('u')->dropConstraint($key()->references('u', ['id'])),
                new MariaDbDialect(),
                ['ALTER TABLE `t` DROP FOREIGN KEY `fk`', 'ALTER TABLE `t` RENAME TO `u`'],
            ],
        ];
    }

    /** A foreign key given the table's old name in its statement keeps the new one in its definition. */
    public function testARenameLeavesTheForeignKeyOnItsTableAsItWasDefined(): void
    {
        $key = ForeignKey::create('fk')->columns(['a'])->references('u', ['id']);
        $statements = Table::alter('t')->renameTo('u')->constraint($key)->toStatements(new MariaDbDialect());

        $this->assertSame(['ALTER TABLE `t` ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `t` (`id`)', 'ALTER TABLE `t` RENAME TO `u`'], $statements);
        $this->assertSame('u', $key->referenceTable);
    }

    #[DataProvider('actionProvider')]
    public function testEachActionMariaDbRunsRenders(ForeignKeyAction $action): void
    {
        $key = ForeignKey::create('fk')->columns(['a'])->references('r', ['id'])->onDelete($action)->onUpdate($action);

        $this->assertSame(
            "CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `r` (`id`) ON DELETE {$action->value} ON UPDATE {$action->value}",
            new MariaDbDialect()->renderForeignKey($key)
        );
    }

    /** @return array<string, array{ForeignKeyAction}> */
    public static function actionProvider(): array
    {
        return [
            'CASCADE' => [ForeignKeyAction::CASCADE],
            'SET NULL' => [ForeignKeyAction::SET_NULL],
            'RESTRICT' => [ForeignKeyAction::RESTRICT],
            'NO ACTION' => [ForeignKeyAction::NO_ACTION],
        ];
    }

    /** @param Closure(): string $render */
    #[DataProvider('refusedProvider')]
    public function testWhatMariaDbHasNoFormOfIsRefused(Closure $render, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        $render();
    }

    /** @return array<string, array{Closure(): string, string}> */
    public static function refusedProvider(): array
    {
        $key = static fn (): ForeignKey => ForeignKey::create('fk')->columns(['a'])->references('r', ['id']);
        $index = static fn (): Index => Index::create('i')->table('t')->columns(['a']);
        $expression = 'MariaDB takes no expression as an index key; index a generated column that holds it.';
        $descending = 'MariaDB supports a descending index key from 10.8, and this dialect ';
        $apart = ' Table::toStatements() gives it an ALTER TABLE of its own.';
        $lost = "MariaDB can lose a table's foreign keys to its rename beside another operation in one ALTER TABLE.{$apart}";
        $rename = 'MariaDB supports RENAME COLUMN from 10.5, and this dialect ';
        $refusals = [
            'a renamed column, on 10.4' => [static fn (): string => Table::alter('t')->renameColumn('a', 'b')->toSql(new MariaDbDialect('10.4.34')), "{$rename}renders for 10.4.34."],
            'a renamed column, without a version' => [
                static fn (): string => Table::alter('t')->renameColumn('a', 'b')->toSql(new MariaDbDialect()),
                "{$rename}has no version; give it the server's, or build it with Dialect::fromPdo().",
            ],
            'a renamed column after a dropped one, in statements of their own' => [
                static fn (): string => implode('; ', Table::alter('t')->dropColumn('b')->renameColumn('a', 'b')->toStatements(new MariaDbDialect('10.4'))),
                "{$rename}renders for 10.4.",
            ],
            'a renamed column in a diff' => [
                static fn (): string => implode('; ', Schema::diff(
                    Table::create('t')->column(Column::create('a', DataType::Int)),
                    Table::create('t')->column(Column::create('b', DataType::Int)),
                    ['a' => 'b']
                )->toStatements(new MariaDbDialect('10.4'))),
                "{$rename}renders for 10.4.",
            ],
            'a rename of the table after another operation' => [
                static fn (): string => Table::alter('t')->addColumn(Column::create('b', DataType::Int))->renameTo('u')->toSql(new MariaDbDialect('13.1')),
                $lost,
            ],
            'a rename of the table before another operation' => [
                static fn (): string => Table::alter('t')->renameTo('u')->comment('x')->toSql(new MariaDb105Dialect()),
                $lost,
            ],
            'a change to a column beside its rename' => [
                static fn (): string => Table::alter('t')->renameColumn('a', 'b')->modifyColumn(Column::create('b', DataType::BigInt))->toSql(new MariaDbDialect('13.1')),
                "MariaDB takes no change to column b beside its rename in one ALTER TABLE.{$apart}",
            ],
            'a rename of a column beside its drop' => [
                static fn (): string => Table::alter('t')->dropColumn('a')->renameColumn('a', 'b')->toSql(new MariaDbDialect('13.1')),
                "MariaDB takes no change to column a beside its rename in one ALTER TABLE.{$apart}",
            ],
            'a foreign key added again, without a version' => [
                static fn (): string => Table::alter('t')->dropConstraint($key())->constraint($key())->toSql(new MariaDbDialect()),
                'MariaDB supports foreign key fk dropped and added again in one ALTER TABLE from 12.1, and this dialect has no version; '
                . "give it the server's, or build it with Dialect::fromPdo().{$apart}",
            ],
            'a foreign key added again, on 12.0' => [
                static fn (): string => Table::alter('t')->dropConstraint('fk')->constraint($key())->toSql(new MariaDbDialect('12.0')),
                "MariaDB supports foreign key fk dropped and added again in one ALTER TABLE from 12.1, and this dialect renders for 12.0.{$apart}",
            ],
            'a foreign key added again after a drop by its name' => [
                static fn (): string => Table::alter('t')->dropConstraint('fk')->constraint($key())->toSql(new MariaDbDialect('13.1')),
                'MariaDB takes no foreign key added by the name of one that DROP CONSTRAINT drops in the same ALTER TABLE; '
                . "give dropConstraint() the foreign key fk itself, not its name.{$apart}",
            ],
            'a CHECK added by the name of a foreign key dropped' => [
                static fn (): string => Table::alter('t')->dropConstraint($key())->constraint(Check::create('fk')->condition('a > 0'))->toSql(new MariaDbDialect('13.1')),
                "MariaDB takes no CHECK fk beside the drop of the foreign key by that name in one ALTER TABLE.{$apart}",
            ],
            'a foreign key added NOT VALID' => [
                static fn (): string => Table::alter('t')->constraint($key()->notValid())->toSql(new MariaDbDialect('13.1')),
                'MariaDB has no NOT VALID: it checks every row of t as it adds a constraint.',
            ],
            'a CHECK added NOT VALID, in statements of their own' => [
                static fn (): string => implode('; ', Table::alter('t')->constraint(Check::create('ck')->condition('a > 0')->notValid())->renameTo('u')->toStatements(new MariaDb105Dialect())),
                'MariaDB has no NOT VALID: it checks every row of t as it adds a constraint.',
            ],
            'a constraint validated' => [
                static fn (): string => Table::alter('t')->validateConstraint('fk')->toSql(new MariaDbDialect('13.1')),
                'MariaDB has no VALIDATE CONSTRAINT: it checks every row of t as it adds a constraint, such as fk.',
            ],
            'a rename of the table under LOCK=NONE' => [
                static fn (): string => Table::alter('t')->renameTo('u')->lock(AlterLock::None)->algorithm(AlterAlgorithm::Copy)->toSql(new MariaDbDialect('13.1')),
                'MariaDB renames a table only under LOCK=EXCLUSIVE, not LOCK=NONE; rename t in a Table::alter() of its own, without lock().',
            ],
            'a rename of the table after another operation under LOCK=SHARED, in statements of their own' => [
                static fn (): string => implode('; ', Table::alter('t')->dropColumn('a')->renameTo('u')->lock(AlterLock::Shared)->toStatements(new MariaDb105Dialect())),
                'MariaDB renames a table only under LOCK=EXCLUSIVE, not LOCK=SHARED; rename t in a Table::alter() of its own, without lock().',
            ],
            'a rename of the table under ALGORITHM=COPY' => [
                static fn (): string => Table::alter('t')->renameTo('u')->algorithm(AlterAlgorithm::Copy)->toSql(new MariaDbDialect('13.1')),
                "MariaDB loses a table's foreign keys to a rename under ALGORITHM=COPY; rename t in a Table::alter() of its own, without algorithm().",
            ],
            'a rename of the table before another operation under ALGORITHM=COPY, in statements of their own' => [
                static fn (): string => implode('; ', Table::alter('t')->renameTo('u')->dropColumn('a')->lock(AlterLock::Exclusive)->algorithm(AlterAlgorithm::Copy)->toStatements(new MariaDbDialect())),
                "MariaDB loses a table's foreign keys to a rename under ALGORITHM=COPY; rename t in a Table::alter() of its own, without algorithm().",
            ],
            'a constraint dropped by its name under ALGORITHM=COPY' => [
                static fn (): string => Table::alter('t')->dropConstraint('fk')->algorithm(AlterAlgorithm::Copy)->toSql(new MariaDbDialect('13.1')),
                'MariaDB keeps a foreign key that DROP CONSTRAINT names under ALGORITHM=COPY; give dropConstraint() the constraint fk itself, not its name.',
            ],
            'an expression as a key' => [static fn (): string => $index()->columns([Expr::func('LOWER', 'a')])->toSql(new MariaDbDialect()), $expression],
            'an expression in an order' => [
                static fn (): string => $index()->columns([new Order(Expr::func('LOWER', 'a'), Direction::DESC)])->toSql(new MariaDbDialect('11.8')),
                $expression,
            ],
            'an expression inside a table' => [
                static fn (): string => Table::alter('t')->index(Index::create('i')->columns([Expr::add(Expr::ref('a'), 1)]))->toSql(new MariaDbDialect()),
                $expression,
            ],
            'NULLS FIRST on a key' => [
                static fn (): string => $index()->columns([new Order('a')->nullsFirst()])->toSql(new MariaDbDialect()),
                'MariaDB has no NULLS FIRST or NULLS LAST on an index key.',
            ],
            'a descending key before 10.8' => [
                static fn (): string => $index()->columns([new Order('a', Direction::DESC)])->toSql(new MariaDbDialect('10.7')),
                $descending . 'renders for 10.7.',
            ],
            'a descending key without a version' => [
                static fn (): string => $index()->columns([new Order('a', Direction::DESC)])->toSql(new MariaDbDialect()),
                $descending . 'has no version',
            ],
            'a partial index' => [
                static fn (): string => $index()->where(Expr::isNull('b'))->toSql(new MariaDbDialect()),
                'MariaDB has no partial index; an index there holds every row of its table.',
            ],
            'INCLUDE' => [
                static fn (): string => $index()->include(['b'])->toSql(new MariaDbDialect()),
                'MariaDB has no INCLUDE on an index; add the columns to its keys.',
            ],
            'USING HASH' => [
                static fn (): string => $index()->using(IndexMethod::Hash)->toSql(new MariaDbDialect()),
                "MariaDB builds an InnoDB index USING HASH as a B-tree, or as a hash in a hidden column when it is unique; drop using(), and a MEMORY table's index is a hash.",
            ],
        ];

        foreach ([IndexMethod::Gist, IndexMethod::SpGist, IndexMethod::Gin, IndexMethod::Brin] as $method) {
            $refusals["USING {$method->value}"] = [
                static fn (): string => Table::create('t')->column(Column::create('a', DataType::Int))->index(Index::create('i')->columns(['a'])->using($method))->toSql(new MariaDbDialect()),
                "MariaDB has no {$method->value} index; it builds an index as a B-tree.",
            ];
        }

        return $refusals + [
            'ON DELETE SET DEFAULT' => [
                static fn (): string => new MariaDbDialect()->renderForeignKey($key()->onDelete(ForeignKeyAction::SET_DEFAULT)),
                self::SET_DEFAULT,
            ],
            'ON UPDATE SET DEFAULT' => [
                static fn (): string => new MariaDbDialect()->renderForeignKey($key()->onUpdate(ForeignKeyAction::SET_DEFAULT)),
                self::SET_DEFAULT,
            ],
            'SET DEFAULT inside a table' => [
                static fn (): string => Table::alter('t')->constraint($key()->onDelete(ForeignKeyAction::SET_DEFAULT))->toSql(new MariaDb105Dialect()),
                self::SET_DEFAULT,
            ],
            'DROP SEQUENCE CASCADE' => [
                static fn (): string => Sequence::drop('s')->cascade()->toSql(new MariaDbDialect()),
                self::DROP_SEQUENCE,
            ],
            'DROP SEQUENCE RESTRICT' => [
                static fn (): string => Sequence::drop('s')->restrict()->toSql(new MariaDb105Dialect()),
                self::DROP_SEQUENCE,
            ],
            'CREATE TEMPORARY VIEW' => [
                static fn (): string => View::create('v')->temporary()->query(Select::create()->select('id')->from('t'))->toSql(new MariaDbDialect()),
                'MariaDB does not support CREATE TEMPORARY VIEW.',
            ],
            'NOT NULL on a generated column' => [
                static fn (): string => Column::create('b', DataType::Int)->nullable(false)->generatedAs(Expr::ref('a'), stored: true)->toSql(new MariaDbDialect()),
                'MariaDB has no NOT NULL on a generated column, which holds NULL wherever its expression gives one; drop nullable(false) from b.',
            ],
            'NOT NULL on a generated column, in its table' => [
                static fn (): string => Table::create('t')->column(Column::create('a', DataType::Int))->column(Column::create('b', DataType::Int)->nullable(false)->generatedAs(Expr::ref('a')))->toSql(new MariaDbDialect()),
                'MariaDB has no NOT NULL on a generated column, which holds NULL wherever its expression gives one; drop nullable(false) from b.',
            ],
            'a generated primary key' => [
                static fn (): string => Column::create('b', DataType::Int)->primaryKey()->generatedAs(Expr::ref('a'), stored: true)->toSql(new MariaDbDialect()),
                'MariaDB has no primary key on a generated column; index b as UNIQUE instead.',
            ],
            'a virtual generated primary key, modified' => [
                static fn (): string => Table::alter('t')->modifyColumn(Column::create('b', DataType::Int)->primaryKey()->generatedAs(Expr::ref('a')))->toSql(new MariaDbDialect()),
                'MariaDB has no primary key on a generated column; index b as UNIQUE instead.',
            ],
            'a column comment of 1025 characters' => [
                static fn (): string => Column::create('a', DataType::Int)->comment(str_repeat('a', 1025))->toSql(new MariaDbDialect()),
                'MariaDB keeps a column comment of up to 1024 characters, and the comment of a has 1025.',
            ],
            'a column comment of 1025 characters, added' => [
                static fn (): string => Table::alter('t')->addColumn(Column::create('a', DataType::Int)->comment(str_repeat('é', 1025)))->toSql(new MariaDbDialect()),
                'MariaDB keeps a column comment of up to 1024 characters, and the comment of a has 1025.',
            ],
            'a table comment of 2049 characters' => [
                static fn (): string => Table::create('t')->column(Column::create('a', DataType::Int))->comment(str_repeat('é', 2049))->toSql(new MariaDbDialect()),
                'MariaDB keeps a table comment of up to 2048 characters, and the comment of t has 2049.',
            ],
            'a table comment of 2049 characters, changed' => [
                static fn (): string => Table::alter('t')->comment(str_repeat('a', 2049))->toSql(new MariaDbDialect()),
                'MariaDB keeps a table comment of up to 2048 characters, and the comment of t has 2049.',
            ],
            'U+10000 in a column comment' => [
                static fn (): string => Column::create('a', DataType::Int)->comment("a \u{10000}")->toSql(new MariaDbDialect()),
                self::BEYOND_BMP . 'a.',
            ],
            'an emoji in a column comment, in its table' => [
                static fn (): string => Table::create('t')->column(Column::create('a', DataType::Int)->comment('🙂'))->toSql(new MariaDbDialect()),
                self::BEYOND_BMP . 'a.',
            ],
            'U+10FFFF in a table comment' => [
                static fn (): string => Table::create('t')->column(Column::create('a', DataType::Int))->comment("\u{10FFFF} t")->toSql(new MariaDbDialect()),
                self::BEYOND_BMP . 't.',
            ],
            'an emoji in a table comment, changed' => [
                static fn (): string => Table::alter('t')->comment('🙂')->toSql(new MariaDbDialect()),
                self::BEYOND_BMP . 't.',
            ],
        ];
    }
}
