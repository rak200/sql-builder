<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction as SortDirection;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls as NullsPlacement;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * @internal
 */
#[CoversClass(Select::class)]
#[CoversClass(SelectRenderer::class)]
final class SelectTest extends TestCase
{
    public function testEmptySelectRendersSelectStar(): void
    {
        $this->assertSame('SELECT *', (string) Select::create());
    }

    public function testSelectColumns(): void
    {
        $sql = (string) Select::create()->select('id', 'name', 'email');

        $this->assertSame('SELECT `id`, `name`, `email`', $sql);
    }

    public function testSelectPassesThroughExpressionArguments(): void
    {
        $sql = (string) Select::create()->select(Expression::count(), Expression::ref('country'));

        $this->assertSame('SELECT COUNT(*) AS `COUNT`, `country`', $sql);
    }

    public function testDistinct(): void
    {
        $sql = (string) Select::create()->distinct()->select('country');

        $this->assertSame('SELECT DISTINCT `country`', $sql);
    }

    public function testFromTable(): void
    {
        $sql = (string) Select::create()->from('users');

        $this->assertSame('SELECT * FROM `users`', $sql);
    }

    public function testFromTableWithAlias(): void
    {
        $sql = (string) Select::create()->select('u.id')->from('users', 'u');

        $this->assertSame('SELECT `u`.`id` FROM `users` AS `u`', $sql);
    }

    public function testFromSubqueryRequiresAlias(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Select::create()->from(Select::create()->select('1'));
    }

    public function testFromSubqueryWithAlias(): void
    {
        $inner = Select::create()->select('id')->from('users');
        $outer = Select::create()->select('id')->from($inner, 't');

        $this->assertSame("SELECT `id` FROM ({$inner}) AS `t`", (string) $outer);
    }

    public function testInnerJoin(): void
    {
        $on = Expression::binary('u.role_id', BinaryOperator::Eq, Expression::ref('r.id'));
        $sql = (string) Select::create()
            ->select('u.name', 'r.role')
            ->from('users', 'u')
            ->join('roles', 'r', $on)
        ;

        $this->assertSame(
            'SELECT `u`.`name`, `r`.`role` FROM `users` AS `u` INNER JOIN `roles` AS `r` ON (`u`.`role_id` = `r`.`id`)',
            $sql
        );
    }

    public function testLeftRightFullCrossHelpersEmitCorrectKeywords(): void
    {
        $on = Expression::binary('a.id', BinaryOperator::Eq, Expression::ref('b.id'));

        $left = (string) Select::create()->from('a')->leftJoin('b', null, $on);
        $right = (string) Select::create()->from('a')->rightJoin('b', null, $on);
        $full = (string) Select::create()->from('a')->fullJoin('b', null, $on);

        $this->assertStringContainsString('LEFT JOIN `b`', $left);
        $this->assertStringContainsString('RIGHT JOIN `b`', $right);
        $this->assertStringContainsString('FULL JOIN `b`', $full);
    }

    public function testJoinUsing(): void
    {
        $sql = (string) Select::create()
            ->from('users', 'u')
            ->joinUsing('roles', ['role_id'])
        ;

        $this->assertSame('SELECT * FROM `users` AS `u` INNER JOIN `roles` USING (`role_id`)', $sql);
    }

    public function testWhereAppendsWithAndWhenAlreadySet(): void
    {
        $sql = (string) Select::create()
            ->from('users')
            ->where(Expression::binary('a', BinaryOperator::Eq, 1))
            ->andWhere(Expression::binary('b', BinaryOperator::Eq, 2))
        ;

        $this->assertSame('SELECT * FROM `users` WHERE ((`a` = 1) AND (`b` = 2))', $sql);
    }

    public function testOrWhere(): void
    {
        $sql = (string) Select::create()
            ->from('users')
            ->where(Expression::binary('a', BinaryOperator::Eq, 1))
            ->orWhere(Expression::binary('b', BinaryOperator::Eq, 2))
        ;

        $this->assertSame('SELECT * FROM `users` WHERE ((`a` = 1) OR (`b` = 2))', $sql);
    }

    public function testGroupByAndHaving(): void
    {
        $sql = (string) Select::create()
            ->select('country', Expression::count())
            ->from('users')
            ->groupBy('country')
            ->having(Expression::binary(Expression::count(), BinaryOperator::Gt, Expression::val(10)))
        ;

        $this->assertSame(
            'SELECT `country`, COUNT(*) AS `COUNT` FROM `users` GROUP BY `country` HAVING (COUNT(*) > 10)',
            $sql
        );
    }

    public function testOrderByMultipleEntries(): void
    {
        $sql = (string) Select::create()
            ->from('users')
            ->orderBy('country')
            ->orderBy('name', SortDirection::DESC, NullsPlacement::LAST)
        ;

        $this->assertSame(
            'SELECT * FROM `users` ORDER BY `country` ASC, `name` DESC NULLS LAST',
            $sql
        );
    }

    public function testLimitOffset(): void
    {
        $sql = (string) Select::create()->from('users')->limit(20)->offset(40);

        $this->assertSame('SELECT * FROM `users` LIMIT 20 OFFSET 40', $sql);
    }

    public function testLimitRejectsNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Select::create()->limit(-1);
    }

    public function testOffsetRejectsNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Select::create()->offset(-1);
    }

    public function testFullPipeline(): void
    {
        $sql = (string) Select::create()
            ->distinct()
            ->select('u.id', 'u.name')
            ->from('users', 'u')
            ->join('roles', 'r', Expression::binary('u.role_id', BinaryOperator::Eq, Expression::ref('r.id')))
            ->where(Expression::binary('u.active', BinaryOperator::Eq, 1))
            ->groupBy('u.id')
            ->orderBy('u.name')
            ->limit(10)
        ;

        $this->assertSame(
            'SELECT DISTINCT `u`.`id`, `u`.`name` FROM `users` AS `u` '
            . 'INNER JOIN `roles` AS `r` ON (`u`.`role_id` = `r`.`id`) '
            . 'WHERE (`u`.`active` = 1) GROUP BY `u`.`id` ORDER BY `u`.`name` ASC LIMIT 10',
            $sql
        );
    }

    public function testWithDeclaresACte(): void
    {
        $sql = (string) Select::create()->with('a', Select::create()->select('id')->from('users'))->select('id')->from('a');

        $this->assertSame('WITH `a` AS (SELECT `id` FROM `users`) SELECT `id` FROM `a`', $sql);
    }

    public function testWithRecursivePromotesTheWholeClause(): void
    {
        $base = Select::create()->select('id')->from('users');
        $sql = (string) Select::create()->withRecursive('n', Set::create($base)->union($base, all: true), ['id'])->select('id')->from('n');

        $this->assertSame(
            'WITH RECURSIVE `n` (`id`) AS ((SELECT `id` FROM `users`) UNION ALL (SELECT `id` FROM `users`)) SELECT `id` FROM `n`',
            $sql
        );
    }

    public function testCrossJoinTakesNoCondition(): void
    {
        $this->assertSame('SELECT * FROM `a` CROSS JOIN `b` AS `x`', (string) Select::create()->from('a')->crossJoin('b', 'x'));
    }

    public function testNaturalJoinsCoverEveryType(): void
    {
        $this->assertSame('SELECT * FROM `a` NATURAL INNER JOIN `b`', (string) Select::create()->from('a')->naturalJoin('b'));
        $this->assertSame('SELECT * FROM `a` NATURAL LEFT JOIN `b`', (string) Select::create()->from('a')->naturalLeftJoin('b'));
        $this->assertSame('SELECT * FROM `a` NATURAL RIGHT JOIN `b`', (string) Select::create()->from('a')->naturalRightJoin('b'));
        $this->assertSame('SELECT * FROM `a` NATURAL FULL JOIN `b`', (string) Select::create()->from('a')->naturalFullJoin('b'));
    }

    public function testUsingJoinsCoverEveryOuterType(): void
    {
        $this->assertSame('SELECT * FROM `a` LEFT JOIN `b` USING (`id`)', (string) Select::create()->from('a')->leftJoinUsing('b', ['id']));
        $this->assertSame('SELECT * FROM `a` RIGHT JOIN `b` USING (`id`)', (string) Select::create()->from('a')->rightJoinUsing('b', ['id']));
        $this->assertSame('SELECT * FROM `a` FULL JOIN `b` USING (`id`)', (string) Select::create()->from('a')->fullJoinUsing('b', ['id']));
    }

    public function testGroupByKeepsAnExpression(): void
    {
        $this->assertSame('SELECT * FROM `a` GROUP BY YEAR(day)', (string) Select::create()->from('a')->groupBy(Expression::raw('YEAR(day)')));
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
        $renderer = new class(new DefaultDialect()) extends SelectRenderer {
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
        $select = Select::create()
            ->with('c', Select::create()->select('id')->from('t'))
            ->select('id')
            ->from('users', 'u')
            ->join('roles', 'r', Expr::raw('TRUE'))
            ->where(Expr::binary('a', Binary::Eq, 1))
            ->groupBy('a')
            ->having(Expr::raw('COUNT(*) > 1'))
            ->orderBy('a', Direction::DESC)
            ->limit(5)
            ->offset(10)
        ;

        return [
            'renderWith' => ['renderWith', [$select], 'WITH `c` AS (SELECT `id` FROM `t`) '],
            'renderSelectClause' => ['renderSelectClause', [$select], 'SELECT `id`'],
            'renderFrom' => ['renderFrom', [$select], ' FROM `users` AS `u`'],
            'renderJoins' => ['renderJoins', [$select], ' INNER JOIN `roles` AS `r` ON TRUE'],
            'renderWhere' => ['renderWhere', [$select], ' WHERE (`a` = 1)'],
            'renderGroupBy' => ['renderGroupBy', [$select], ' GROUP BY `a`'],
            'renderHaving' => ['renderHaving', [$select], ' HAVING COUNT(*) > 1'],
            'renderOrderBy' => ['renderOrderBy', [$select], ' ORDER BY `a` DESC'],
            'renderLimitOffset' => ['renderLimitOffset', [$select], ' LIMIT 5 OFFSET 10'],
        ];
    }

    public function testALimitAndAnOffsetOfZeroAreAccepted(): void
    {
        $this->assertSame('SELECT * FROM `t` LIMIT 0 OFFSET 0', (string) Select::create()->from('t')->limit(0)->offset(0));
    }

    public function testTheStatementIsTrimmed(): void
    {
        $this->assertSame('SELECT 1', (string) Select::create()->select(Expression::raw('1 ')));
    }

    /** Each reset drops its clause and leaves every other (#74). */
    #[DataProvider('resets')]
    public function testEachResetDropsItsClauseAndNoOther(callable $reset, string $sql): void
    {
        $select = self::everyClause();

        $this->assertSame($select, $reset($select));
        $this->assertSame($sql, $select->toSql(new DefaultDialect()));
    }

    /**
     * Each reset, and the statement {@see everyClause()} renders after it.
     *
     * @return iterable<string, array{callable(Select): Select, string}>
     */
    public static function resets(): iterable
    {
        yield 'resetSelect()' => [static fn (Select $q): Select => $q->resetSelect(), 'SELECT * FROM `t` WHERE (`a` = 1) GROUP BY `g` HAVING (`n` > 1) ORDER BY `id` ASC LIMIT 10 OFFSET 20'];

        yield 'resetWhere()' => [static fn (Select $q): Select => $q->resetWhere(), 'SELECT `id` FROM `t` GROUP BY `g` HAVING (`n` > 1) ORDER BY `id` ASC LIMIT 10 OFFSET 20'];

        yield 'resetGroupBy()' => [static fn (Select $q): Select => $q->resetGroupBy(), 'SELECT `id` FROM `t` WHERE (`a` = 1) HAVING (`n` > 1) ORDER BY `id` ASC LIMIT 10 OFFSET 20'];

        yield 'resetHaving()' => [static fn (Select $q): Select => $q->resetHaving(), 'SELECT `id` FROM `t` WHERE (`a` = 1) GROUP BY `g` ORDER BY `id` ASC LIMIT 10 OFFSET 20'];

        yield 'resetOrderBy()' => [static fn (Select $q): Select => $q->resetOrderBy(), 'SELECT `id` FROM `t` WHERE (`a` = 1) GROUP BY `g` HAVING (`n` > 1) LIMIT 10 OFFSET 20'];

        yield 'resetLimit()' => [static fn (Select $q): Select => $q->resetLimit(), 'SELECT `id` FROM `t` WHERE (`a` = 1) GROUP BY `g` HAVING (`n` > 1) ORDER BY `id` ASC LIMIT -1 OFFSET 20'];

        yield 'resetOffset()' => [static fn (Select $q): Select => $q->resetOffset(), 'SELECT `id` FROM `t` WHERE (`a` = 1) GROUP BY `g` HAVING (`n` > 1) ORDER BY `id` ASC LIMIT 10'];
    }

    /** After a reset, the clause starts again from what is added next (#74). */
    public function testAResetClauseStartsAgain(): void
    {
        $select = self::everyClause()->resetSelect()->select('name')->resetOrderBy()->orderBy('name', SortDirection::DESC)->resetWhere()->where(Expression::eq('b', 2));

        $this->assertSame('SELECT `name` FROM `t` WHERE (`b` = 2) GROUP BY `g` HAVING (`n` > 1) ORDER BY `name` DESC LIMIT 10 OFFSET 20', $select->toSql(new DefaultDialect()));
    }

    /** Resetting a copy leaves the original as it was (#74). */
    public function testResettingACopyLeavesTheOriginal(): void
    {
        $original = self::everyClause();
        $sql = $original->toSql(new DefaultDialect());

        (clone $original)->resetSelect()->resetWhere()->resetGroupBy()->resetHaving()->resetOrderBy()->resetLimit()->resetOffset();

        $this->assertSame($sql, $original->toSql(new DefaultDialect()));
    }

    /** A count and a page from one definition (#74). */
    public function testACountAndAPageComeFromOneDefinition(): void
    {
        $base = Select::create()->select('id', 'name')->from('users')->where(Expression::eq('active', true))->orderBy('name')->limit(20)->offset(40);
        $count = (clone $base)->resetSelect()->select(Expression::count())->resetOrderBy()->resetLimit()->resetOffset();

        $this->assertSame('SELECT COUNT(*) AS `COUNT` FROM `users` WHERE (`active` = TRUE)', $count->toSql(new DefaultDialect()));
        $this->assertSame('SELECT `id`, `name` FROM `users` WHERE (`active` = TRUE) ORDER BY `name` ASC LIMIT 20 OFFSET 40', $base->toSql(new DefaultDialect()));
    }

    /** `orHaving()` OR-composes with the condition before it, and starts one where there is none (#74). */
    public function testOrHavingOrComposesWithTheConditionBeforeIt(): void
    {
        $select = Select::create()->from('t')->groupBy('g');

        $this->assertSame('SELECT * FROM `t` GROUP BY `g` HAVING (`n` > 1)', (clone $select)->orHaving(Expression::gt('n', 1))->toSql(new DefaultDialect()));
        $this->assertSame(
            'SELECT * FROM `t` GROUP BY `g` HAVING (((`n` > 1) AND (`m` > 2)) OR (`n` < 0))',
            $select->having(Expression::gt('n', 1))->having(Expression::gt('m', 2))->orHaving(Expression::lt('n', 0))->toSql(new DefaultDialect()),
        );
    }

    /** A SELECT with a clause of every kind a reset drops. */
    private static function everyClause(): Select
    {
        return Select::create()->select('id')->from('t')->where(Expression::eq('a', 1))->groupBy('g')->having(Expression::gt('n', 1))
            ->orderBy('id')->limit(10)->offset(20)
        ;
    }
}
