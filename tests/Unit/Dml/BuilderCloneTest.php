<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * A cloned builder is independent of the one it came from, its lists included (#52).
 *
 * @internal
 */
#[CoversClass(Select::class)]
#[CoversClass(Set::class)]
#[CoversClass(Table::class)]
final class BuilderCloneTest extends TestCase
{
    /** @param Closure(Select): mixed $change */
    #[DataProvider('selectListProvider')]
    public function testChangingAClonedSelectLeavesTheOriginalAlone(Closure $change): void
    {
        $original = Select::create()->select('id')->from('t');
        $copy = clone $original;

        $change($copy);

        $this->assertSame('SELECT `id` FROM `t`', (string) $original);
        $this->assertNotSame((string) $original, (string) $copy);
    }

    /** @return array<string, array{Closure(Select): mixed}> */
    public static function selectListProvider(): array
    {
        return [
            'columns' => [static fn (Select $select): Select => $select->select('extra')],
            'joins' => [static fn (Select $select): Select => $select->join('u', null, Expression::raw('TRUE'))],
            'group by' => [static fn (Select $select): Select => $select->groupBy('id')],
            'order by' => [static fn (Select $select): Select => $select->orderBy('id')],
            'common table expressions' => [static fn (Select $select): Select => $select->with('w', Select::create()->select('id')->from('x'))],
        ];
    }

    public function testChangingAClonedSetLeavesTheOriginalAlone(): void
    {
        $original = Set::create(Select::create()->select('id')->from('a'))->union(Select::create()->select('id')->from('b'));
        $copy = clone $original;

        $copy->orderBy('id');

        $this->assertSame('(SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)', (string) $original);
        $this->assertSame('(SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`) ORDER BY `id` ASC', (string) $copy);
    }

    /** @param Closure(Table): mixed $change */
    #[DataProvider('tableListProvider')]
    public function testChangingAClonedTableLeavesTheOriginalAlone(Closure $change): void
    {
        $original = Table::create('t')->column(Column::create('id', DataType::Int));
        $copy = clone $original;

        $change($copy);

        $this->assertSame('CREATE TABLE `t` (`id` INT NULL)', (string) $original);
        $this->assertNotSame((string) $original, (string) $copy);
    }

    /** @return array<string, array{Closure(Table): mixed}> */
    public static function tableListProvider(): array
    {
        return [
            'columns' => [static fn (Table $table): Table => $table->column(Column::create('extra', DataType::Int))],
            'indexes' => [static fn (Table $table): Table => $table->index(Index::create('ix_id')->columns(['id']))],
            'constraints' => [static fn (Table $table): Table => $table->constraint(Check::create('chk_id')->condition('id > 0'))],
        ];
    }
}
