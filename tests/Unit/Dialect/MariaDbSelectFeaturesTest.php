<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\GroupingExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JoinRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\OrderRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SelectRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SetRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\WindowRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * The SELECT features MariaDB has no form of, or spells its own way.
 *
 * The MariaDB dialects refuse LATERAL and FULL joins, CUBE, GROUPING SETS and a GROUPS frame, render a
 * ROLLUP that is the whole GROUP BY as `WITH ROLLUP`, and emulate NULL placement. What each renders here was
 * executed against MariaDB 11.8 and 13.1 when the behaviour was written (#36). They also read a set
 * operand with a WITH of its own from a derived table, as executed against 10.5, 11.8 and 13.1 (#127).
 *
 * @internal
 */
#[CoversClass(JoinRenderer::class)]
#[CoversClass(SelectRenderer::class)]
#[CoversClass(GroupingExpressionRenderer::class)]
#[CoversClass(OrderRenderer::class)]
#[CoversClass(SetRenderer::class)]
#[CoversClass(WindowRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
final class MariaDbSelectFeaturesTest extends TestCase
{
    private const string ROLLUP_REFUSED = 'MariaDB supports ROLLUP only as the whole GROUP BY, over plain '
        . 'expressions, where it renders as WITH ROLLUP.';

    public function testALateralJoinIsRefused(): void
    {
        $recent = Select::create()->select('id')->from('orders');
        $query = Select::create()->select('u.id')->from('users', 'u')
            ->lateralJoin($recent, 'r', Expression::raw('TRUE'))
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('MariaDB does not support LATERAL joins.');

        $query->toSql(new MariaDbDialect());
    }

    /**
     * @param Closure(): Select  $query
     * @param Closure(): Dialect $dialect
     */
    #[DataProvider('fullJoinProvider')]
    public function testAFullJoinIsRefused(Closure $query, Closure $dialect): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('MariaDB does not support FULL joins; it would read FULL as a table alias and run an inner join.');

        $query()->toSql($dialect());
    }

    /** @return array<string, array{Closure(): Select, Closure(): Dialect}> */
    public static function fullJoinProvider(): array
    {
        $on = static fn (): Select => Select::create()->select('a.id')->from('a')
            ->fullJoin('b', null, Expression::binary('a.id', BinaryOperator::Eq, Expression::ref('b.id')))
        ;
        $using = static fn (): Select => Select::create()->select('id')->from('a')->fullJoinUsing('b', ['id']);
        $natural = static fn (): Select => Select::create()->select('id')->from('a')->naturalFullJoin('b');
        $base = static fn (): Dialect => new MariaDbDialect();

        return [
            'ON' => [$on, $base],
            'USING' => [$using, $base],
            'NATURAL' => [$natural, $base],
            'USING, on 10.5 and later' => [$using, static fn (): Dialect => new MariaDb105Dialect()],
        ];
    }

    /**
     * MariaDB parses no WITH inside a parenthesized set operand, first or last, so the operand is
     * read from a derived table, which MariaDB requires to be named. An operand without a WITH keeps
     * its parentheses, with its ORDER BY and LIMIT inside them.
     *
     * @param Closure(): Dialect $dialect
     */
    #[DataProvider('mariaDbProvider')]
    public function testASetOperandWithAWithOfItsOwnIsReadFromADerivedTable(Closure $dialect): void
    {
        $dialect = $dialect();
        $counted = Select::create()->with('c', Select::create()->select(Expression::val(1)->as('n')))->select('n')->from('c');
        $last = Select::create()->select(Expression::val(2)->as('n'))->orderBy('n')->limit(1);
        $derived = '(SELECT * FROM (WITH `c` AS (SELECT 1 AS `n`) SELECT `n` FROM `c`) AS `operand`)';
        $limited = '(SELECT 2 AS `n` ORDER BY `n` ASC LIMIT 1)';

        $this->assertSame($derived . ' UNION ' . $limited, Set::create($counted)->union($last)->toSql($dialect));
        $this->assertSame($limited . ' UNION ' . $derived, Set::create($last)->union($counted)->toSql($dialect));
    }

    /**
     * Both MariaDB dialects.
     *
     * @return array<string, array{Closure(): Dialect}>
     */
    public static function mariaDbProvider(): array
    {
        return [
            'MariaDbDialect' => [static fn (): Dialect => new MariaDbDialect()],
            'MariaDb105Dialect' => [static fn (): Dialect => new MariaDb105Dialect()],
        ];
    }

    public function testAPlainJoinStillRenders(): void
    {
        $sql = Select::create()->select('u.id')->from('users', 'u')
            ->join('orders', 'o', Expression::binary('o.user_id', BinaryOperator::Eq, Expression::ref('u.id')))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame(
            'SELECT `u`.`id` FROM `users` AS `u` INNER JOIN `orders` AS `o` ON (`o`.`user_id` = `u`.`id`)',
            $sql
        );
    }

    public function testAWholeClauseRollupRendersWithRollup(): void
    {
        $sql = Select::create()->select('region', 'product')->from('sales')
            ->groupBy(Expression::rollup('region', 'product'))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT `region`, `product` FROM `sales` GROUP BY `region`, `product` WITH ROLLUP', $sql);
    }

    public function testARollupItemRendersThroughTheMariaDbDialect(): void
    {
        // A schema-qualified column is flattened by MariaDB's schema simulation and by nothing
        // else, so it shows which dialect rendered the item.
        $sql = Select::create()->select('region')->from('sales')
            ->groupBy(Expression::rollup('rep.sales.region'))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT `region` FROM `sales` GROUP BY `rep_sales`.`region` WITH ROLLUP', $sql);
    }

    public function testAPlainGroupByStillRenders(): void
    {
        $sql = Select::create()->select('region')->from('sales')->groupBy('region')->toSql(new MariaDbDialect());

        $this->assertSame('SELECT `region` FROM `sales` GROUP BY `region`', $sql);
    }

    public function testARollupBesideOrderByIsRefused(): void
    {
        $query = Select::create()->select('region')->from('sales')
            ->groupBy(Expression::rollup('region'))
            ->orderBy('region')
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage(
            'MariaDB refuses ORDER BY on a statement grouped WITH ROLLUP; order the rows in an outer query.'
        );

        $query->toSql(new MariaDbDialect());
    }

    #[DataProvider('refusedGroupingProvider')]
    public function testAGroupingWithoutAMariaDbFormIsRefused(Select $query, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        $query->toSql(new MariaDbDialect());
    }

    /** @return array<string, array{Select, string}> */
    public static function refusedGroupingProvider(): array
    {
        $sales = static fn (): Select => Select::create()->select('region')->from('sales');

        return [
            'a ROLLUP after a column' => [$sales()->groupBy('region', Expression::rollup('product')), self::ROLLUP_REFUSED],
            'a ROLLUP before a column' => [$sales()->groupBy(Expression::rollup('region'), 'product'), self::ROLLUP_REFUSED],
            'a ROLLUP with a composite item' => [
                $sales()->groupBy(Expression::rollup(['region', 'product'], 'channel')),
                self::ROLLUP_REFUSED,
            ],
            'an empty ROLLUP' => [$sales()->groupBy(Expression::rollup()), self::ROLLUP_REFUSED],
            'CUBE' => [$sales()->groupBy(Expression::cube('region')), 'MariaDB does not support CUBE.'],
            'GROUPING SETS' => [
                $sales()->groupBy(Expression::groupingSets(['region'], [])),
                'MariaDB does not support GROUPING SETS.',
            ],
        ];
    }

    /** A frame that groups() sets is refused, naming the form MariaDB runs (#204). */
    public function testAGroupsFrameIsRefused(): void
    {
        $query = Select::create()
            ->select(Expression::over(Expression::sum('n'), Window::create()->orderBy('n')->groups('BETWEEN 1 PRECEDING AND CURRENT ROW')))
            ->from('t')
        ;

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage(
            'MariaDB does not support GROUPS frames; number the groups with DENSE_RANK() over the same '
            . 'PARTITION BY and ORDER BY in a derived table, and use range() over that number.'
        );

        $query->toSql(new MariaDbDialect('13.1'));
    }

    /** The other frames render, and so does one given whole, whatever it says. */
    public function testAnyOtherFrameRenders(): void
    {
        $framed = static fn (Window $window): string => $window->orderBy('n')->toSql(new MariaDbDialect());

        $this->assertSame('(ORDER BY `n` ASC ROWS UNBOUNDED PRECEDING)', $framed(Window::create()->rows('UNBOUNDED PRECEDING')));
        $this->assertSame('(ORDER BY `n` ASC RANGE UNBOUNDED PRECEDING)', $framed(Window::create()->range('UNBOUNDED PRECEDING')));
        $this->assertSame('(ORDER BY `n` ASC GROUPS UNBOUNDED PRECEDING)', $framed(Window::create()->frame('GROUPS UNBOUNDED PRECEDING')));
    }

    public function testAnOrderWithoutNullPlacementIsUnchanged(): void
    {
        $sql = Select::create()->select('id')->from('users')->orderBy('name')->toSql(new MariaDbDialect());

        $this->assertSame('SELECT `id` FROM `users` ORDER BY `name` ASC', $sql);
    }

    public function testNullsFirstSortsOnIsNullDescending(): void
    {
        $sql = Select::create()->select('id')->from('users')
            ->orderBy('name', Direction::ASC, Nulls::FIRST)
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT `id` FROM `users` ORDER BY `name` IS NULL DESC, `name` ASC', $sql);
    }

    public function testNullsLastSortsOnIsNullAscending(): void
    {
        $sql = Select::create()->select('id')->from('users')
            ->orderBy('name', Direction::DESC, Nulls::LAST)
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT `id` FROM `users` ORDER BY `name` IS NULL ASC, `name` DESC', $sql);
    }

    public function testTheEmulationBindsAValueOncePerPlaceholder(): void
    {
        $prepared = Select::create()->select('id')->from('users')
            ->orderBy(Expression::func('COALESCE', 'name', Expression::val('zz')), Direction::ASC, Nulls::FIRST)
            ->prepare(new MariaDbDialect())
        ;

        $this->assertSame(
            'SELECT `id` FROM `users` ORDER BY COALESCE(`name`, ?) IS NULL DESC, COALESCE(`name`, ?) ASC',
            $prepared->sql
        );
        $this->assertSame(['zz', 'zz'], $prepared->parameters);
    }

    public function testTheEmulationReachesAWindowOrder(): void
    {
        $sql = Select::create()
            ->select(Expression::over(Expression::func('ROW_NUMBER'), Window::create()->orderBy('name', Direction::ASC, Nulls::LAST)))
            ->from('users')
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT ROW_NUMBER() OVER (ORDER BY `name` IS NULL ASC, `name` ASC) FROM `users`', $sql);
    }
}
