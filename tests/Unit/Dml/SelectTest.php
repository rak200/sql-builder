<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Lock\Strength as LockStrength;
use Rak200\SqlBuilder\Common\Enum\Lock\WaitPolicy as LockWaitPolicy;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction as SortDirection;
use Rak200\SqlBuilder\Common\Enum\Sort\Nulls as NullsPlacement;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SelectRenderer;
use Rak200\SqlBuilder\Dml\Lock;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * @internal
 */
#[CoversClass(Select::class)]
#[CoversClass(SelectRenderer::class)]
#[CoversClass(Lock::class)]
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

    /** Columns that all sort one way compare as two rows: `>` ascending, `<` descending (#71). */
    public function testASeekOverColumnsSortedOneWayComparesTwoRows(): void
    {
        $this->assertSame(
            "SELECT * FROM `posts` WHERE ((`created_at`, `id`) > ('2026-01-01', 7)) ORDER BY `created_at` ASC, `id` ASC",
            (string) Select::create()->from('posts')->orderBy('created_at')->orderBy('id')->seekAfter(['created_at' => '2026-01-01', 'id' => 7])
        );
        $this->assertSame(
            "SELECT * FROM `posts` WHERE ((`created_at`, `id`) < ('2026-01-01', 7)) ORDER BY `created_at` DESC, `id` DESC",
            (string) Select::create()->from('posts')->orderBy('created_at', SortDirection::DESC)->orderBy('id', SortDirection::DESC)
                ->seekAfter(['created_at' => '2026-01-01', 'id' => 7])
        );
    }

    public function testASeekOverOneColumnComparesIt(): void
    {
        $this->assertSame('SELECT * FROM `t` WHERE (`id` > 7) ORDER BY `id` ASC', (string) Select::create()->from('t')->orderBy('id')->seekAfter(['id' => 7]));
        $this->assertSame(
            'SELECT * FROM `t` WHERE (`id` < 7) ORDER BY `id` DESC',
            (string) Select::create()->from('t')->orderBy('id', SortDirection::DESC)->seekAfter(['id' => 7])
        );
    }

    /** A row comparison has one direction, so columns sorted both ways compare one by one. */
    public function testASeekOverColumnsSortedBothWaysComparesThemOneByOne(): void
    {
        $this->assertSame(
            'SELECT * FROM `t` WHERE (((`a` > 1) OR ((`a` = 1) AND (`b` < 2))) OR (((`a` = 1) AND (`b` = 2)) AND (`c` > 3)))'
            . ' ORDER BY `a` ASC, `b` DESC, `c` ASC',
            (string) Select::create()->from('t')->orderBy('a')->orderBy('b', SortDirection::DESC)->orderBy('c')->seekAfter(['a' => 1, 'b' => 2, 'c' => 3])
        );
        $this->assertSame(
            'SELECT * FROM `t` WHERE ((`a` < 1) OR ((`a` = 1) AND (`b` > 2))) ORDER BY `a` DESC, `b` ASC',
            (string) Select::create()->from('t')->orderBy('a', SortDirection::DESC)->orderBy('b')->seekAfter(['a' => 1, 'b' => 2])
        );
    }

    /** Every value binds, a parameter stays one to rebind, and the condition joins the WHERE. */
    public function testASeekBindsItsValuesAndJoinsTheCondition(): void
    {
        $prepared = Select::create()->from('t')->where(Expression::eq('published', true))
            ->orderBy('a')->orderBy('b', SortDirection::DESC)->seekAfter(['a' => 'x', 'b' => Expression::param('b', 5)])
            ->prepare(new PostgresDialect())
        ;

        $this->assertSame('SELECT * FROM "t" WHERE (("published" = ?) AND (("a" > ?) OR (("a" = ?) AND ("b" < ?)))) ORDER BY "a" ASC, "b" DESC', $prepared->sql);
        $this->assertSame([true, 'x', 'x', 5], $prepared->parameters);

        $rows = Select::create()->from('t')->orderBy('a')->orderBy('b')->seekAfter(['a' => 'x', 'b' => 5])->prepare(new PostgresDialect());

        $this->assertSame('SELECT * FROM "t" WHERE (("a", "b") > (?, ?)) ORDER BY "a" ASC, "b" ASC', $rows->sql);
        $this->assertSame(['x', 5], $rows->parameters);
    }

    /** A query given as a value is a subquery, in a row as in a comparison of its own. */
    public function testASeekReadsAQueryAsASubquery(): void
    {
        $created = Select::create()->select('created_at')->from('posts')->where(Expression::eq('id', 42));
        $latest = Set::create(Select::create()->select('id')->from('a'))->union(Select::create()->select('id')->from('b'));

        $this->assertSame(
            'SELECT * FROM `posts` WHERE ((`created_at`, `id`) > ((SELECT `created_at` FROM `posts` WHERE (`id` = 42)), ((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`))))'
            . ' ORDER BY `created_at` ASC, `id` ASC',
            (string) Select::create()->from('posts')->orderBy('created_at')->orderBy('id')->seekAfter(['created_at' => $created, 'id' => $latest])
        );
        $this->assertSame(
            'SELECT * FROM `posts` WHERE ((`created_at` > (SELECT `created_at` FROM `posts` WHERE (`id` = 42))) OR ((`created_at` = (SELECT `created_at` FROM `posts` WHERE (`id` = 42))) AND (`id` < 42)))'
            . ' ORDER BY `created_at` ASC, `id` DESC',
            (string) Select::create()->from('posts')->orderBy('created_at')->orderBy('id', SortDirection::DESC)->seekAfter(['created_at' => $created, 'id' => 42])
        );
    }

    public function testASeekWithNoOrderIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('seekAfter() follows the ORDER BY, and the query has none: call orderBy() first.');

        Select::create()->from('t')->seekAfter(['id' => 1]);
    }

    /**
     * @param array<mixed> $cursor
     */
    #[DataProvider('seeksRefused')]
    public function testASeekTheOrderCannotFollowIsRefused(Select $query, array $cursor, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        // @phpstan-ignore argument.type (a cursor keyed by position is what the case refuses)
        $query->seekAfter($cursor);
    }

    /**
     * @return iterable<string, array{Select, array<mixed>, string}>
     */
    public static function seeksRefused(): iterable
    {
        $ordered = static fn (): Select => Select::create()->from('t')->orderBy('a')->orderBy('id');

        yield 'an order by an expression' => [
            Select::create()->from('t')->orderBy('a')->orderBy(Expression::func('LOWER', 'name')),
            ['a' => 1, 'name' => 'x'],
            'seekAfter() keys the cursor by the columns the ORDER BY sorts on, and it sorts on an expression.',
        ];

        yield 'an order that places NULLs' => [
            Select::create()->from('t')->orderBy('a')->orderBy('b', SortDirection::ASC, NullsPlacement::LAST),
            ['a' => 1, 'b' => 2],
            'The ORDER BY places the NULLs of b, which seekAfter() cannot follow, as no comparison matches a NULL.',
        ];

        yield 'the columns in another order' => [
            $ordered(),
            ['id' => 1, 'a' => 2],
            'The cursor is keyed by id, a, and the ORDER BY sorts on a, id: seekAfter() takes a value for each of those columns, keyed by it, in that order.',
        ];

        yield 'a column missing' => [
            $ordered(),
            ['a' => 1],
            'The cursor is keyed by a, and the ORDER BY sorts on a, id: seekAfter() takes a value for each of those columns, keyed by it, in that order.',
        ];

        yield 'a column more' => [
            $ordered(),
            ['a' => 1, 'id' => 2, 'title' => 'x'],
            'The cursor is keyed by a, id, title, and the ORDER BY sorts on a, id: seekAfter() takes a value for each of those columns, keyed by it, in that order.',
        ];

        yield 'no value' => [
            $ordered(),
            [],
            'The cursor is keyed by nothing, and the ORDER BY sorts on a, id: seekAfter() takes a value for each of those columns, keyed by it, in that order.',
        ];

        yield 'values by position' => [
            $ordered(),
            [1, 2],
            'The cursor is keyed by 0, 1, and the ORDER BY sorts on a, id: seekAfter() takes a value for each of those columns, keyed by it, in that order.',
        ];

        yield 'a null value' => [
            $ordered(),
            ['a' => 1, 'id' => null],
            'The cursor holds a null for id, which no comparison matches.',
        ];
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

    /** The lock goes after LIMIT and OFFSET, the one place MariaDB takes it (#69). */
    public function testForUpdateLocksAfterLimitAndOffset(): void
    {
        $query = Select::create()->select('id')->from('jobs')->where(Expr::isNull('taken_at'))->orderBy('id')->limit(10)->offset(20)->forUpdate();

        $this->assertSame('SELECT `id` FROM `jobs` WHERE (`taken_at` IS NULL) ORDER BY `id` ASC LIMIT 10 OFFSET 20 FOR UPDATE', $query->toSql(new DefaultDialect()));
        $this->assertSame(LockStrength::Update, $query->lock?->strength);
    }

    public function testForShareTakesAShareLock(): void
    {
        $query = Select::create()->from('jobs')->forShare();

        $this->assertSame('SELECT * FROM `jobs` FOR SHARE', $query->toSql(new DefaultDialect()));
        $this->assertSame(LockStrength::Share, $query->lock?->strength);
    }

    public function testALockNamesItsTablesAfterOf(): void
    {
        $query = Select::create()->select('j.id')->from('jobs', 'j')->join('users', 'u', Expr::eq('u.id', Expr::ref('j.user_id')))->forUpdate('j', 'u');

        $this->assertSame('SELECT `j`.`id` FROM `jobs` AS `j` INNER JOIN `users` AS `u` ON (`u`.`id` = `j`.`user_id`) FOR UPDATE OF `j`, `u`', $query->toSql(new DefaultDialect()));
        $this->assertSame(['j', 'u'], $query->lock?->tables);
        $this->assertSame('SELECT * FROM `jobs` FOR SHARE OF `jobs` NOWAIT', Select::create()->from('jobs')->forShare('jobs')->noWait()->toSql(new DefaultDialect()));
    }

    public function testNoWaitAndSkipLockedEachReplaceTheOther(): void
    {
        $query = Select::create()->from('jobs')->forUpdate()->noWait();

        $this->assertSame('SELECT * FROM `jobs` FOR UPDATE NOWAIT', $query->toSql(new DefaultDialect()));
        $this->assertSame('SELECT * FROM `jobs` FOR UPDATE SKIP LOCKED', $query->skipLocked()->toSql(new DefaultDialect()));
        $this->assertSame('SELECT * FROM `jobs` FOR UPDATE NOWAIT', $query->noWait()->toSql(new DefaultDialect()));
    }

    /** A lock replaces the one before it whole: its tables, and what it does about a held row. */
    public function testEachLockReplacesTheOneBefore(): void
    {
        $query = Select::create()->from('jobs', 'j')->forUpdate('j')->skipLocked()->forShare();

        $this->assertSame('SELECT * FROM `jobs` AS `j` FOR SHARE', $query->toSql(new DefaultDialect()));
        $lock = $query->lock;
        $this->assertNotNull($lock);
        $this->assertSame([], $lock->tables);
        $this->assertSame(LockWaitPolicy::Block, $lock->wait);
    }

    public function testResetLockDropsTheLock(): void
    {
        $query = Select::create()->from('jobs')->forUpdate()->skipLocked()->resetLock();

        $this->assertNull($query->lock);
        $this->assertSame('SELECT * FROM `jobs`', $query->toSql(new DefaultDialect()));
    }

    /** @param callable(Select): Select $wait */
    #[DataProvider('waitsWithoutALock')]
    public function testAWaitPolicyNeedsALock(callable $wait, string $method): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("{$method} says what the lock does about a row another transaction holds, and the query takes no lock: call forUpdate() or forShare() first.");

        $wait(Select::create()->from('jobs'));
    }

    /** @return iterable<string, array{callable(Select): Select, string}> */
    public static function waitsWithoutALock(): iterable
    {
        yield 'noWait() on a query with no lock' => [static fn (Select $query): Select => $query->noWait(), 'noWait()'];

        yield 'skipLocked() on a query with no lock' => [static fn (Select $query): Select => $query->skipLocked(), 'skipLocked()'];

        yield 'skipLocked() after resetLock()' => [static fn (Select $query): Select => $query->forUpdate()->resetLock()->skipLocked(), 'skipLocked()'];
    }

    public function testALockRefusesATableWithASchema(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A lock names each table as the FROM clause does, by its alias where it has one and without a schema, and "public.jobs" is not such a name.');

        Select::create()->from('public.jobs')->forShare('public.jobs');
    }

    /** The first order of each customer: the ORDER BY starts with the DISTINCT ON column and breaks ties (#89). */
    public function testDistinctOnKeepsTheFirstRowOfEachGroup(): void
    {
        $query = Select::create()
            ->distinctOn('customer_id')
            ->select('customer_id', 'created_at')
            ->from('orders')
            ->orderBy('customer_id')
            ->orderBy('created_at', Direction::DESC)
            ->orderBy('id')
        ;

        $this->assertSame('SELECT DISTINCT ON (`customer_id`) `customer_id`, `created_at` FROM `orders` ORDER BY `customer_id` ASC, `created_at` DESC, `id` ASC', $query->toSql(new DefaultDialect()));
        $this->assertEquals([Expr::ref('customer_id')], $query->distinctOn->toArray());
    }

    public function testEachDistinctOnAppendsAndTakesAnExpression(): void
    {
        $query = Select::create()->distinctOn('a')->distinctOn(Expr::raw('LOWER(b)'), 'c')->from('t');

        $this->assertSame('SELECT DISTINCT ON (`a`, LOWER(b), `c`) * FROM `t`', $query->toSql(new DefaultDialect()));
    }

    /** The rows DISTINCT ON keeps are already distinct, and PostgreSQL rejects the two keywords together. */
    public function testDistinctOnRendersAloneBesideDistinct(): void
    {
        $this->assertSame('SELECT DISTINCT ON (`a`) `a`, `b` FROM `t`', Select::create()->distinct()->distinctOn('a')->select('a', 'b')->from('t')->toSql(new DefaultDialect()));
        $this->assertSame('SELECT DISTINCT ON (`a`) `a`, `b` FROM `t`', Select::create()->distinctOn('a')->distinct()->select('a', 'b')->from('t')->toSql(new DefaultDialect()));
    }

    public function testResetDistinctOnLeavesDistinctAsItWas(): void
    {
        $this->assertSame('SELECT `a` FROM `t`', Select::create()->distinctOn('a')->select('a')->from('t')->resetDistinctOn()->toSql(new DefaultDialect()));
        $this->assertSame('SELECT DISTINCT `a` FROM `t`', Select::create()->distinct()->distinctOn('a')->select('a')->from('t')->resetDistinctOn()->toSql(new DefaultDialect()));
    }

    public function testACloneKeepsItsOwnDistinctOn(): void
    {
        $query = Select::create()->distinctOn('a')->from('t');
        $copy = (clone $query)->distinctOn('b');

        $this->assertSame('SELECT DISTINCT ON (`a`) * FROM `t`', $query->toSql(new DefaultDialect()));
        $this->assertSame('SELECT DISTINCT ON (`a`, `b`) * FROM `t`', $copy->toSql(new DefaultDialect()));
    }

    /**
     * The cursor filters the rows before DISTINCT ON keeps one of each group, so the group a page
     * ended on would come back on the next with another of its rows (#89).
     *
     * @param callable(): mixed $build
     */
    #[DataProvider('seekingDistinctOn')]
    public function testSeekAfterAndDistinctOnRefuseEachOther(callable $build): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('seekAfter() puts its cursor in the WHERE, which filters the rows before DISTINCT ON keeps one of each group, so a group from the page before would come back with another of its rows: read the DISTINCT ON query as a derived table, and seek in the outer query.');

        $build();
    }

    /** @return iterable<string, array{callable(): mixed}> */
    public static function seekingDistinctOn(): iterable
    {
        yield 'seekAfter() on a query with DISTINCT ON' => [static fn (): Select => Select::create()->distinctOn('customer_id')->from('orders')->orderBy('customer_id')->orderBy('id')->seekAfter(['customer_id' => 10, 'id' => 3])];

        yield 'distinctOn() on a query that seeks' => [static fn (): Select => Select::create()->from('orders')->orderBy('customer_id')->seekAfter(['customer_id' => 10])->distinctOn('customer_id')];

        yield 'distinctOn() after a reset of another clause' => [static fn (): Select => Select::create()->from('orders')->orderBy('customer_id')->seekAfter(['customer_id' => 10])->resetOrderBy()->distinctOn('customer_id')];
    }

    /** resetWhere() drops the cursor with the rest of the WHERE, and a seekAfter() that threw put none there. */
    public function testDistinctOnFollowsAQueryThatNoLongerSeeks(): void
    {
        $reset = Select::create()->from('orders')->orderBy('customer_id')->seekAfter(['customer_id' => 10])->resetWhere()->distinctOn('customer_id');
        $this->assertSame('SELECT DISTINCT ON (`customer_id`) * FROM `orders` ORDER BY `customer_id` ASC', $reset->toSql(new DefaultDialect()));

        $failed = Select::create()->from('orders')->orderBy('customer_id');

        try {
            $failed->seekAfter(['id' => 10]);
            $this->fail('seekAfter() took a cursor keyed by a column the ORDER BY does not sort on.');
        } catch (InvalidArgumentException) {
            $this->assertSame('SELECT DISTINCT ON (`customer_id`) * FROM `orders` ORDER BY `customer_id` ASC', $failed->distinctOn('customer_id')->toSql(new DefaultDialect()));
        }
    }

    /** The derived-table form the refusal points to: DISTINCT ON inside, the cursor outside (#89). */
    public function testTheOuterQuerySeeksOverDistinctOn(): void
    {
        $firstOrders = Select::create()->distinctOn('customer_id')->select('customer_id', 'id')->from('orders')->orderBy('customer_id')->orderBy('id');
        $page = Select::create()->from($firstOrders, 'f')->orderBy('customer_id')->limit(2)->seekAfter(['customer_id' => 10]);

        $this->assertSame('SELECT * FROM (SELECT DISTINCT ON (`customer_id`) `customer_id`, `id` FROM `orders` ORDER BY `customer_id` ASC, `id` ASC) AS `f` WHERE (`customer_id` > 10) ORDER BY `customer_id` ASC LIMIT 2', $page->toSql(new DefaultDialect()));
    }

    /** A SELECT with a clause of every kind a reset drops. */
    private static function everyClause(): Select
    {
        return Select::create()->select('id')->from('t')->where(Expression::eq('a', 1))->groupBy('g')->having(Expression::gt('n', 1))
            ->orderBy('id')->limit(10)->offset(20)
        ;
    }
}
