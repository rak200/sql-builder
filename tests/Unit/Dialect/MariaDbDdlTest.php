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
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\IndexRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ViewRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * DDL in MariaDB's own terms: how it spells a sequence's options, and what it has no form of.
 *
 * Each form, and each statement a refusal stands for, was executed against MariaDB 11.8 and 13.1
 * when it was written (#111, #112, #113, #114, #115), and each part of an index against 10.4 to
 * 13.1 (#86).
 *
 * @internal
 */
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(ForeignKeyRenderer::class)]
#[CoversClass(IndexRenderer::class)]
#[CoversClass(SequenceRenderer::class)]
#[CoversClass(ViewRenderer::class)]
final class MariaDbDdlTest extends TestCase
{
    private const string SET_DEFAULT = 'MariaDB does not support SET DEFAULT on a foreign key; it would run it as RESTRICT.';

    private const string DROP_SEQUENCE = 'MariaDB DROP SEQUENCE does not support CASCADE / RESTRICT.';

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
            'a rename beside another operation' => [
                static fn (): string => Table::alter('t')->dropColumn('a')->renameColumn('b', 'c')->toSql(new MariaDbDialect()),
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
        ];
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
        $refusals = [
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
        ];
    }
}
