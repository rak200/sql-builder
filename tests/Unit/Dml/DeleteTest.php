<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction as SortDirection;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\DeleteRenderer;
use Rak200\SqlBuilder\Dml\Delete;

/**
 * @internal
 */
#[CoversClass(Delete::class)]
#[CoversClass(DeleteRenderer::class)]
final class DeleteTest extends TestCase
{
    public function testRequiresTargetTable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) Delete::create();
    }

    public function testDeleteWithoutWhere(): void
    {
        $sql = (string) Delete::create()->from('users');

        $this->assertSame('DELETE FROM `users`', $sql);
    }

    public function testDeleteWithAlias(): void
    {
        $sql = (string) Delete::create()->from('users', 'u');

        $this->assertSame('DELETE FROM `users` AS `u`', $sql);
    }

    public function testDeleteWithWhere(): void
    {
        $sql = (string) Delete::create()
            ->from('users')
            ->where(Expression::binary('active', BinaryOperator::Eq, 0))
        ;

        $this->assertSame('DELETE FROM `users` WHERE (`active` = 0)', $sql);
    }

    public function testAndWhereCombinesWithAnd(): void
    {
        $sql = (string) Delete::create()
            ->from('users')
            ->where(Expression::binary('a', BinaryOperator::Eq, 1))
            ->andWhere(Expression::binary('b', BinaryOperator::Eq, 2))
        ;

        $this->assertSame(
            'DELETE FROM `users` WHERE ((`a` = 1) AND (`b` = 2))',
            $sql
        );
    }

    public function testOrWhereCombinesWithOr(): void
    {
        $sql = (string) Delete::create()
            ->from('users')
            ->where(Expression::binary('a', BinaryOperator::Eq, 1))
            ->orWhere(Expression::binary('b', BinaryOperator::Eq, 2))
        ;

        $this->assertSame(
            'DELETE FROM `users` WHERE ((`a` = 1) OR (`b` = 2))',
            $sql
        );
    }

    public function testUsingSingleTable(): void
    {
        $sql = (string) Delete::create()
            ->from('users', 'u')
            ->using('audit', 'a')
            ->where(Expression::binary('u.id', BinaryOperator::Eq, Expression::ref('a.user_id')))
        ;

        $this->assertSame(
            'DELETE FROM `users` AS `u` USING `audit` AS `a` WHERE (`u`.`id` = `a`.`user_id`)',
            $sql
        );
    }

    public function testUsingMultipleTables(): void
    {
        $sql = (string) Delete::create()
            ->from('t')
            ->using('a')
            ->using('b', 'b2')
        ;

        $this->assertStringContainsString('USING `a`, `b` AS `b2`', $sql);
    }

    public function testOrderBy(): void
    {
        $sql = (string) Delete::create()->from('users')->orderBy('id', SortDirection::DESC);

        $this->assertSame('DELETE FROM `users` ORDER BY `id` DESC', $sql);
    }

    public function testLimit(): void
    {
        $sql = (string) Delete::create()->from('users')->limit(100);

        $this->assertSame('DELETE FROM `users` LIMIT 100', $sql);
    }

    public function testLimitRejectsNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Delete::create()->limit(-1);
    }

    public function testReturningWithColumnNames(): void
    {
        $sql = (string) Delete::create()->from('users')->returning('id', 'email');

        $this->assertSame('DELETE FROM `users` RETURNING `id`, `email`', $sql);
    }

    public function testReturningWithExpressions(): void
    {
        $sql = (string) Delete::create()
            ->from('users')
            ->returning(Expression::ref('u.id'))
        ;

        $this->assertStringEndsWith('RETURNING `u`.`id`', $sql);
    }

    public function testFullPipelineClauseOrder(): void
    {
        $sql = (string) Delete::create()
            ->from('users', 'u')
            ->using('audit', 'a')
            ->where(Expression::binary('u.id', BinaryOperator::Eq, Expression::ref('a.user_id')))
            ->orderBy('u.id', SortDirection::DESC)
            ->limit(100)
            ->returning('u.id')
        ;

        $this->assertSame(
            'DELETE FROM `users` AS `u` USING `audit` AS `a` '
            . 'WHERE (`u`.`id` = `a`.`user_id`) ORDER BY `u`.`id` DESC LIMIT 100 RETURNING `u`.`id`',
            $sql
        );
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame('DELETE FROM "t"', Delete::create()->from('t')->toSql(new PostgresDialect()));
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
        $renderer = new class(new DefaultDialect()) extends DeleteRenderer {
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
        $delete = Delete::create()
            ->from('t')
            ->using('o')
            ->where(Expr::raw('TRUE'))
            ->orderBy('a')
            ->limit(2)
            ->returning('id')
        ;

        return [
            'renderUsing' => ['renderUsing', [$delete], ' USING `o`'],
            'renderWhere' => ['renderWhere', [$delete], ' WHERE TRUE'],
            'renderOrderBy' => ['renderOrderBy', [$delete], ' ORDER BY `a` ASC'],
            'renderReturning' => ['renderReturning', [$delete], ' RETURNING `id`'],
        ];
    }

    public function testALimitOfZeroIsAccepted(): void
    {
        $this->assertSame('DELETE FROM `t` LIMIT 0', (string) Delete::create()->from('t')->limit(0));
    }

    public function testEveryListRendersWithTheGivenDialect(): void
    {
        $this->assertSame('DELETE FROM "t" USING "o" ORDER BY "a" ASC RETURNING "id"', Delete::create()->from('t')->using('o')->orderBy('a')->returning('id')->toSql(self::doubleQuoting()));
    }

    /**
     * A condition that holds for every row is refused wherever it would reach the WHERE, as an empty
     * `whereEquals()` map is (#74).
     */
    #[DataProvider('everyRow')]
    public function testAConditionThatHoldsForEveryRowIsRefused(callable $add): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The condition holds for every row, as an Expr::and() of no terms does, and on a DELETE would remove every row.');

        $add(Delete::create()->from('t'));
    }

    /**
     * Each way a condition that holds for every row reaches the WHERE.
     *
     * @return iterable<string, array{callable(Delete): Delete}>
     */
    public static function everyRow(): iterable
    {
        yield 'where()' => [static fn (Delete $q): Delete => $q->where(Expression::and())];

        yield 'andWhere(), after a condition' => [static fn (Delete $q): Delete => $q->where(Expression::eq('id', 1))->andWhere(Expression::and())];

        yield 'orWhere(), after a condition' => [static fn (Delete $q): Delete => $q->where(Expression::eq('id', 1))->orWhere(Expression::and())];

        yield 'an OR that one settles' => [static fn (Delete $q): Delete => $q->where(Expression::or(Expression::eq('id', 1), Expression::and()))];
    }

    /** A condition that holds for no row is taken, and an empty AND inside a condition drops out (#74). */
    public function testAConditionThatHoldsForNoRowIsTaken(): void
    {
        $this->assertStringEndsWith(' WHERE (1 = 0)', Delete::create()->from('t')->where(Expression::or())->toSql(new DefaultDialect()));
        $this->assertStringEndsWith(' WHERE (`id` = 1)', Delete::create()->from('t')->where(Expression::and(Expression::eq('id', 1), Expression::and()))->toSql(new DefaultDialect()));
    }

    /** A default dialect quoting with double quotes, so a list rendered with any other dialect shows. */
    private static function doubleQuoting(): DefaultDialect
    {
        return new class extends DefaultDialect {
            public function quoteIdentifier(string $identifier): string
            {
                return $this->quoteParts($identifier, '"');
            }
        };
    }
}
