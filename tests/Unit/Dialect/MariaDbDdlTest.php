<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ViewRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;

/**
 * DDL in MariaDB's own terms: how it spells a sequence's options, and what it has no form of.
 *
 * Each form, and each statement a refusal stands for, was executed against MariaDB 11.8 and 13.1
 * when it was written (#111, #112, #113, #114, #115).
 *
 * @internal
 */
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(ForeignKeyRenderer::class)]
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

        return [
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
