<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction as SortDirection;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * @internal
 */
#[CoversClass(Set::class)]
#[CoversClass(SetRenderer::class)]
final class SetTest extends TestCase
{
    public function testCreateWrapsSingleQueryInParentheses(): void
    {
        $a = $this->selectFrom('a');
        $set = Set::create($a);

        $this->assertSame("({$a})", (string) $set);
    }

    public function testUnion(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $this->assertSame("({$a}) UNION ({$b})", (string) Set::create($a)->union($b));
    }

    public function testUnionAll(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $this->assertSame("({$a}) UNION ALL ({$b})", (string) Set::create($a)->union($b, all: true));
    }

    public function testExcept(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $this->assertSame("({$a}) EXCEPT ({$b})", (string) Set::create($a)->except($b));
    }

    public function testIntersect(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $this->assertSame("({$a}) INTERSECT ({$b})", (string) Set::create($a)->intersect($b));
    }

    public function testExceptAll(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $this->assertSame("({$a}) EXCEPT ALL ({$b})", (string) Set::create($a)->except($b, all: true));
    }

    public function testIntersectAll(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $this->assertSame("({$a}) INTERSECT ALL ({$b})", (string) Set::create($a)->intersect($b, all: true));
    }

    public function testEachOperatorIsRecordedWithItsAll(): void
    {
        $set = Set::create($this->selectFrom('a'))
            ->union($this->selectFrom('b'), all: true)
            ->except($this->selectFrom('c'), all: true)
            ->intersect($this->selectFrom('d'), all: true)
            ->except($this->selectFrom('e'))
            ->intersect($this->selectFrom('f'))
        ;

        $this->assertSame([null, Set::UNION_ALL, Set::EXCEPT_ALL, Set::INTERSECT_ALL, Set::EXCEPT, Set::INTERSECT], array_column($set->operations, 'type'));
        $this->assertSame(['EXCEPT ALL', 'INTERSECT ALL'], [Set::EXCEPT_ALL, Set::INTERSECT_ALL]);
    }

    public function testChainedOperators(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');
        $c = $this->selectFrom('c');
        $d = $this->selectFrom('d');

        $sql = (string) Set::create($a)->union($b)->except($c)->intersect($d);

        $this->assertSame("(({$a}) UNION ({$b}) EXCEPT ({$c})) INTERSECT ({$d})", $sql);
    }

    /**
     * The running result goes in parentheses before an INTERSECT that follows a UNION or an EXCEPT, the
     * one place the standard's precedence would reorder the chain, and nowhere else (#120).
     *
     * @param Closure(): Set $chain
     */
    #[DataProvider('chainProvider')]
    public function testAChainIsEvaluatedLeftToRight(Closure $chain, string $sql): void
    {
        $this->assertSame($sql, (string) $chain());
    }

    /**
     * Chains, and the SQL each renders as.
     *
     * @return array<string, array{Closure(): Set, string}>
     */
    public static function chainProvider(): array
    {
        return [
            'INTERSECT after UNION' => [
                static fn (): Set => Set::create(self::ids('a'))->union(self::ids('b'))->intersect(self::ids('c')),
                '((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)) INTERSECT (SELECT `id` FROM `c`)',
            ],
            'INTERSECT after UNION ALL' => [
                static fn (): Set => Set::create(self::ids('a'))->union(self::ids('b'), all: true)->intersect(self::ids('c')),
                '((SELECT `id` FROM `a`) UNION ALL (SELECT `id` FROM `b`)) INTERSECT (SELECT `id` FROM `c`)',
            ],
            'INTERSECT after EXCEPT' => [
                static fn (): Set => Set::create(self::ids('a'))->except(self::ids('b'))->intersect(self::ids('c')),
                '((SELECT `id` FROM `a`) EXCEPT (SELECT `id` FROM `b`)) INTERSECT (SELECT `id` FROM `c`)',
            ],
            'INTERSECT after INTERSECT' => [
                static fn (): Set => Set::create(self::ids('a'))->intersect(self::ids('b'))->intersect(self::ids('c')),
                '(SELECT `id` FROM `a`) INTERSECT (SELECT `id` FROM `b`) INTERSECT (SELECT `id` FROM `c`)',
            ],
            'UNION after INTERSECT' => [
                static fn (): Set => Set::create(self::ids('a'))->intersect(self::ids('b'))->union(self::ids('c')),
                '(SELECT `id` FROM `a`) INTERSECT (SELECT `id` FROM `b`) UNION (SELECT `id` FROM `c`)',
            ],
            'two INTERSECTs after a UNION' => [
                static fn (): Set => Set::create(self::ids('a'))->union(self::ids('b'))->intersect(self::ids('c'))->intersect(self::ids('d')),
                '((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)) INTERSECT (SELECT `id` FROM `c`) INTERSECT (SELECT `id` FROM `d`)',
            ],
            'INTERSECT ALL after UNION ALL' => [
                static fn (): Set => Set::create(self::ids('a'))->union(self::ids('b'), all: true)->intersect(self::ids('c'), all: true),
                '((SELECT `id` FROM `a`) UNION ALL (SELECT `id` FROM `b`)) INTERSECT ALL (SELECT `id` FROM `c`)',
            ],
            'INTERSECT ALL after EXCEPT ALL' => [
                static fn (): Set => Set::create(self::ids('a'))->except(self::ids('b'), all: true)->intersect(self::ids('c'), all: true),
                '((SELECT `id` FROM `a`) EXCEPT ALL (SELECT `id` FROM `b`)) INTERSECT ALL (SELECT `id` FROM `c`)',
            ],
            'INTERSECT after EXCEPT ALL' => [
                static fn (): Set => Set::create(self::ids('a'))->except(self::ids('b'), all: true)->intersect(self::ids('c')),
                '((SELECT `id` FROM `a`) EXCEPT ALL (SELECT `id` FROM `b`)) INTERSECT (SELECT `id` FROM `c`)',
            ],
            'INTERSECT ALL after INTERSECT' => [
                static fn (): Set => Set::create(self::ids('a'))->intersect(self::ids('b'))->intersect(self::ids('c'), all: true),
                '(SELECT `id` FROM `a`) INTERSECT (SELECT `id` FROM `b`) INTERSECT ALL (SELECT `id` FROM `c`)',
            ],
            'EXCEPT ALL after INTERSECT ALL' => [
                static fn (): Set => Set::create(self::ids('a'))->intersect(self::ids('b'), all: true)->except(self::ids('c'), all: true),
                '(SELECT `id` FROM `a`) INTERSECT ALL (SELECT `id` FROM `b`) EXCEPT ALL (SELECT `id` FROM `c`)',
            ],
            'an INTERSECT after each UNION' => [
                static fn (): Set => Set::create(self::ids('a'))->union(self::ids('b'))->intersect(self::ids('c'))->union(self::ids('d'))->intersect(self::ids('e')),
                '(((SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)) INTERSECT (SELECT `id` FROM `c`) UNION (SELECT `id` FROM `d`)) INTERSECT (SELECT `id` FROM `e`)',
            ],
        ];
    }

    public function testOrderByLimitOffsetApplyToCombinedResult(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $sql = (string) Set::create($a)
            ->union($b)
            ->orderBy('id', SortDirection::DESC)
            ->limit(10)
            ->offset(5)
        ;

        $this->assertSame("({$a}) UNION ({$b}) ORDER BY `id` DESC LIMIT 10 OFFSET 5", $sql);
    }

    public function testLimitRejectsNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Set::create($this->selectFrom('a'))->limit(-1);
    }

    public function testOffsetRejectsNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Set::create($this->selectFrom('a'))->offset(-1);
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $sql = Set::create(Select::create()->select('id')->from('users'))
            ->union(Select::create()->select('id')->from('admins'))
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame('(SELECT "id" FROM "users") UNION (SELECT "id" FROM "admins")', $sql);
    }

    public function testPrepareBindsTheValuesOfEveryQuery(): void
    {
        $prepared = Set::create(Select::create()->from('u')->where(Expr::binary('a', Binary::Eq, 1)))
            ->union(Select::create()->from('v')->where(Expr::binary('b', Binary::Eq, 2)))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame('(SELECT * FROM `u` WHERE (`a` = ?)) UNION (SELECT * FROM `v` WHERE (`b` = ?))', $prepared->sql);
        $this->assertSame([1, 2], $prepared->parameters);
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
        $renderer = new class(new DefaultDialect()) extends SetRenderer {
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
        $set = Set::create(Select::create()->select('id')->from('a'))
            ->union(Select::create()->select('id')->from('b'))
            ->orderBy('id')
            ->limit(3)
            ->offset(1)
        ;

        return [
            'renderOperations' => ['renderOperations', [$set], '(SELECT `id` FROM `a`) UNION (SELECT `id` FROM `b`)'],
            'renderOperand' => ['renderOperand', [Select::create()->select('id')->from('a')->limit(1)], '(SELECT `id` FROM `a` LIMIT 1)'],
            'renderRunningResult' => ['renderRunningResult', ['(SELECT 1) UNION (SELECT 2)'], '((SELECT 1) UNION (SELECT 2))'],
            'renderOperator' => ['renderOperator', [Set::INTERSECT_ALL], 'INTERSECT ALL'],
            'renderOrderBy' => ['renderOrderBy', [$set], ' ORDER BY `id` ASC'],
            'renderLimitOffset' => ['renderLimitOffset', [$set], ' LIMIT 3 OFFSET 1'],
        ];
    }

    public function testALimitAndAnOffsetOfZeroAreAccepted(): void
    {
        $this->assertSame('(SELECT * FROM `a`) LIMIT 0 OFFSET 0', (string) Set::create(Select::create()->from('a'))->limit(0)->offset(0));
    }

    public function testAnOffsetAloneRendersAfterTheDefaultUnboundedLimit(): void
    {
        $this->assertSame('(SELECT * FROM `a`) LIMIT -1 OFFSET 2', (string) Set::create(Select::create()->from('a'))->offset(2));
    }

    public function testTheFirstQueryIsRecordedWithoutAnOperator(): void
    {
        $query = Select::create()->from('a');

        $this->assertSame([['type' => null, 'query' => $query]], Set::create($query)->operations);
    }

    private function selectFrom(string $table): Select
    {
        return Select::create()->select('id')->from($table);
    }

    private static function ids(string $table): Select
    {
        return Select::create()->select('id')->from($table);
    }
}
