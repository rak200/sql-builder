<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer;
use ReflectionProperty;

/**
 * @internal
 */
#[CoversClass(Index::class)]
#[CoversClass(IndexRenderer::class)]
final class IndexTest extends TestCase
{
    public function testBasicIndex(): void
    {
        $sql = (string) Index::create('idx_users_email')->table('users')->columns(['email']);

        $this->assertSame('CREATE INDEX `idx_users_email` ON `users` (`email`)', $sql);
    }

    public function testUniqueIndex(): void
    {
        $sql = (string) Index::create('idx_users_email')->table('users')->columns(['email'])->unique();

        $this->assertSame('CREATE UNIQUE INDEX `idx_users_email` ON `users` (`email`)', $sql);
    }

    public function testCompositeIndex(): void
    {
        $sql = (string) Index::create('idx_x')->table('t')->columns(['a', 'b']);

        $this->assertStringContainsString('(`a`, `b`)', $sql);
    }

    public function testIfNotExistsGuardsCreateIndex(): void
    {
        $index = static fn (): Index => Index::create('i')->table('t')->columns(['a']);

        $this->assertSame('CREATE INDEX IF NOT EXISTS `i` ON `t` (`a`)', (string) $index()->ifNotExists());
        $this->assertSame('CREATE UNIQUE INDEX IF NOT EXISTS `i` ON `t` (`a`)', (string) $index()->unique()->ifNotExists());
        $this->assertSame('CREATE INDEX `i` ON `t` (`a`)', (string) $index()->ifNotExists()->ifNotExists(false));
        $this->assertSame('DROP INDEX `i`', (string) Index::drop('i')->ifNotExists());
    }

    /**
     * A key is a column's name, quoted whole; a column, bare; any other expression, in parentheses;
     * or an `Order` over either, with its direction and, where it places them, its NULLs.
     *
     * @param list<ExpressionInterface|Order|string> $keys
     */
    #[DataProvider('keyProvider')]
    public function testEachKeyRendersAsItsKindIsWritten(array $keys, string $sql): void
    {
        $this->assertSame("CREATE INDEX `i` ON `t` ({$sql})", (string) Index::create('i')->table('t')->columns($keys));
    }

    /** @return array<string, array{list<ExpressionInterface|Order|string>, string}> */
    public static function keyProvider(): array
    {
        return [
            'a name, never parsed' => [['created_at DESC'], '`created_at DESC`'],
            'a column reference' => [[Expr::ref('a')], '`a`'],
            'a column, without its alias' => [[Expr::col('a', 'x')], '`a`'],
            'a function' => [[Expr::func('LOWER', 'email')], '(LOWER(`email`))'],
            'an operation' => [[Expr::add(Expr::ref('a'), 1)], '((`a` + 1))'],
            'ascending' => [[new Order('a')], '`a` ASC'],
            'descending' => [[new Order('a', Direction::DESC)], '`a` DESC'],
            'NULLs first' => [[new Order('a')->nullsFirst()], '`a` ASC NULLS FIRST'],
            'NULLs last, descending' => [[new Order('a', Direction::DESC)->nullsLast()], '`a` DESC NULLS LAST'],
            'an expression, descending' => [[new Order(Expr::func('LOWER', 'email'), Direction::DESC)], '(LOWER(`email`)) DESC'],
            'each kind, in order' => [['a', new Order('b', Direction::DESC), Expr::func('LOWER', 'c')], '`a`, `b` DESC, (LOWER(`c`))'],
        ];
    }

    public function testAPartialIndexJoinsItsConditionsWithAnd(): void
    {
        $index = Index::create('i')->table('t')->columns(['a'])->where(Expr::isNull('deleted_at'));

        $this->assertSame('CREATE INDEX `i` ON `t` (`a`) WHERE (`deleted_at` IS NULL)', (string) $index);
        $this->assertSame(
            "CREATE INDEX `i` ON `t` (`a`) WHERE ((`deleted_at` IS NULL) AND (`kind` = 'paid'))",
            (string) $index->where(Expr::eq('kind', 'paid'))
        );
    }

    #[DataProvider('methodProvider')]
    public function testEachMethodRendersAfterTheTable(IndexMethod $method): void
    {
        $this->assertSame("CREATE INDEX `i` ON `t` USING {$method->value} (`a`)", (string) Index::create('i')->table('t')->columns(['a'])->using($method));
    }

    /** @return iterable<string, array{IndexMethod}> */
    public static function methodProvider(): iterable
    {
        foreach (IndexMethod::cases() as $method) {
            yield $method->name => [$method];
        }
    }

    public function testNoMethodLeavesTheStructureToTheEngine(): void
    {
        $this->assertSame('CREATE INDEX `i` ON `t` (`a`)', (string) Index::create('i')->table('t')->columns(['a'])->using(IndexMethod::Hash)->using(null));
    }

    public function testIncludedColumnsRenderAfterTheKeys(): void
    {
        $index = Index::create('i')->table('t')->columns(['a'])->include(['b', 'rep.c']);

        $this->assertSame('CREATE INDEX `i` ON `t` (`a`) INCLUDE (`b`, `rep`.`c`)', (string) $index);
        $this->assertSame('CREATE INDEX `i` ON `t` (`a`)', (string) $index->include([]));
    }

    public function testConcurrentlyBuildsAndDropsWithoutBlockingWrites(): void
    {
        $this->assertSame('CREATE INDEX CONCURRENTLY `i` ON `t` (`a`)', (string) Index::create('i')->table('t')->columns(['a'])->concurrently());
        $this->assertSame('DROP INDEX CONCURRENTLY IF EXISTS `i` CASCADE', (string) Index::drop('i')->ifExists()->cascade()->concurrently());
        $this->assertSame('CREATE INDEX `i` ON `t` (`a`)', (string) Index::create('i')->table('t')->columns(['a'])->concurrently()->concurrently(false));
    }

    public function testEveryPartRendersWherePostgresTakesIt(): void
    {
        $index = Index::create('i')->table('t')
            ->columns([new Order(Expr::func('LOWER', 'email'), Direction::DESC)->nullsLast()])
            ->unique()
            ->where(Expr::isNull('deleted_at'))
            ->using(IndexMethod::BTree)
            ->include(['name'])
            ->concurrently()
            ->ifNotExists()
        ;

        $this->assertSame(
            'CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS `i` ON `t` USING BTREE ((LOWER(`email`)) DESC NULLS LAST) INCLUDE (`name`) WHERE (`deleted_at` IS NULL)',
            (string) $index
        );
    }

    public function testANewIndexHasNoneOfTheParts(): void
    {
        $index = Index::create('i');

        $this->assertNull($index->where);
        $this->assertNull($index->method);
        $this->assertSame([], $index->include);
        $this->assertFalse($index->concurrently);
    }

    /**
     * Inside its table, an index takes each part as CREATE INDEX does, its method after its keys, its
     * `IF NOT EXISTS` in ALTER TABLE alone, and no `CONCURRENTLY`, which the table's statement carries.
     */
    public function testInsideItsTableAnIndexTakesEachPart(): void
    {
        $index = static fn (): Index => Index::create('i')
            ->columns([new Order('a', Direction::DESC), Expr::func('LOWER', 'b')])
            ->unique()
            ->using(IndexMethod::BTree)
            ->include(['c'])
            ->where(Expr::isNull('d'))
            ->concurrently()
            ->ifNotExists()
        ;
        $definition = 'UNIQUE INDEX%s `i` (`a` DESC, (LOWER(`b`))) USING BTREE INCLUDE (`c`) WHERE (`d` IS NULL)';
        $dialect = new DefaultDialect();

        $this->assertSame(sprintf($definition, ''), $dialect->renderIndexDefinition($index(), Table::create('t')));
        $this->assertSame(sprintf($definition, ' IF NOT EXISTS'), $dialect->renderIndexDefinition($index(), Table::alter('t')));
        $this->assertSame(
            'CREATE TABLE `t` (`a` INT NULL, ' . sprintf($definition, '') . ')',
            (string) Table::create('t')->column(Column::create('a', DataType::Int))->index($index())
        );
    }

    public function testNameCanChangeAfterCreation(): void
    {
        $this->assertSame('CREATE INDEX `i2` ON `t` (`a`)', (string) Index::create('i1')->name('i2')->table('t')->columns(['a']));
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame('CREATE INDEX "i" ON "t" ("a")', Index::create('i')->table('t')->columns(['a'])->toSql(new PostgresDialect()));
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
    public function testEachProtectedStepRendersItsFragment(string $method, array $arguments, bool|string $fragment): void
    {
        $renderer = new class(new DefaultDialect()) extends IndexRenderer {
            public function call(string $method, mixed ...$arguments): mixed
            {
                return $this->{$method}(...$arguments);
            }
        };

        $this->assertSame($fragment, $renderer->call($method, ...$arguments));
    }

    /** @return array<string, array{string, list<mixed>, bool|string}> */
    public static function fragmentProvider(): array
    {
        return [
            'renderCreate' => ['renderCreate', [Index::create('i')->table('t')->columns(['a'])->unique()], 'CREATE UNIQUE INDEX `i` ON `t` (`a`)'],
            'renderDrop' => ['renderDrop', [Index::drop('i')->cascade()], 'DROP INDEX `i` CASCADE'],
            'renderName' => ['renderName', [Index::create('rep.i')->table('rep.t')], '`rep.i`'],
            'renderTable' => ['renderTable', [Index::create('i')->table('rep.t')], '`rep`.`t`'],
            'renderConcurrently' => ['renderConcurrently', [Index::create('i')->concurrently()], ' CONCURRENTLY'],
            'renderKeys' => ['renderKeys', [Index::create('i')->columns(['a', 'b'])], '`a`, `b`'],
            'renderKey' => ['renderKey', [new Order('a', Direction::DESC)], '`a` DESC'],
            'renderKeyExpression' => ['renderKeyExpression', [Expr::func('LOWER', 'a')], '(LOWER(`a`))'],
            'renderMethod' => ['renderMethod', [Index::create('i')->using(IndexMethod::Gin)], ' USING GIN'],
            'renderInclude' => ['renderInclude', [Index::create('i')->include(['b'])], ' INCLUDE (`b`)'],
            'renderWhere' => ['renderWhere', [Index::create('i')->where(Expr::isNull('b'))], ' WHERE (`b` IS NULL)'],
            'isColumn' => ['isColumn', [Expr::ref('a')], true],
        ];
    }

    /** An index's name is one identifier, a dot in it included: the schema is its table's (#128). */
    public function testANameIsOneIdentifier(): void
    {
        $this->assertSame('CREATE INDEX `rep.i` ON `rep`.`t` (`a`)', (string) Index::create('rep.i')->table('rep.t')->columns(['a']));
        $this->assertSame('DROP INDEX `rep.i`', (string) Index::drop('rep.i')->table('rep.t'));
    }

    public function testAnUnknownModeIsRefused(): void
    {
        // The mode is set only by the builder's own static constructors, so an unknown one is
        // forced in through reflection: the renderer must still refuse it by name.
        $component = Index::create('i');
        new ReflectionProperty($component, 'mode')->setValue($component, 'BOGUS');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported index mode: BOGUS');

        (string) $component;
    }

    public function testACreateReversesToADropOnTheSameTable(): void
    {
        $index = Index::create('ix')->table('s.t')->columns(['a'])->unique();

        $this->assertSame('DROP INDEX "s"."ix"', $index->reverse()->toSql(new PostgresDialect()));
        $this->assertSame('CREATE UNIQUE INDEX "ix" ON "s"."t" ("a")', $index->toSql(new PostgresDialect()));
    }

    public function testTheReverseTurnsTheGuardAroundAndKeepsTheConcurrency(): void
    {
        $index = Index::create('ix')->table('t')->columns(['a'])->ifNotExists()->concurrently();

        $this->assertSame('DROP INDEX CONCURRENTLY IF EXISTS "ix"', $index->reverse()->toSql(new PostgresDialect()));
    }

    public function testADropCannotBeReversed(): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('DROP INDEX holds no definition of ix, so it cannot be reversed.');

        Index::drop('ix')->table('t')->reverse();
    }
}
