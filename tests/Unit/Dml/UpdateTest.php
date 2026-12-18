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
use Rak200\SqlBuilder\Dialect\Renderer\Dml\UpdateRenderer;
use Rak200\SqlBuilder\Dml\Update;

/**
 * @internal
 */
#[CoversClass(Update::class)]
#[CoversClass(UpdateRenderer::class)]
final class UpdateTest extends TestCase
{
    public function testRequiresTargetTable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) Update::create()->set('a', 1);
    }

    public function testRequiresAtLeastOneSet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) Update::create()->table('t');
    }

    public function testBasicUpdate(): void
    {
        $sql = (string) Update::create()->table('users')->set('name', 'Alice');

        $this->assertSame("UPDATE `users` SET `name` = 'Alice'", $sql);
    }

    public function testUpdateWithAlias(): void
    {
        $sql = (string) Update::create()->table('users', 'u')->set('name', 'Alice');

        $this->assertSame("UPDATE `users` AS `u` SET `name` = 'Alice'", $sql);
    }

    public function testMultipleSets(): void
    {
        $sql = (string) Update::create()
            ->table('users')
            ->set('name', 'Alice')
            ->set('active', true)
        ;

        $this->assertSame("UPDATE `users` SET `name` = 'Alice', `active` = TRUE", $sql);
    }

    public function testSetWithExpressionValue(): void
    {
        $sql = (string) Update::create()
            ->table('users')
            ->set('updated_at', Expression::raw('NOW()'))
        ;

        $this->assertSame('UPDATE `users` SET `updated_at` = NOW()', $sql);
    }

    public function testSetOverridesPreviousValueForSameColumn(): void
    {
        $sql = (string) Update::create()
            ->table('t')
            ->set('a', 1)
            ->set('a', 2)
        ;

        $this->assertSame('UPDATE `t` SET `a` = 2', $sql);
    }

    public function testWithWhere(): void
    {
        $sql = (string) Update::create()
            ->table('users')
            ->set('active', false)
            ->where(Expression::binary('id', BinaryOperator::Eq, 1))
        ;

        $this->assertSame('UPDATE `users` SET `active` = FALSE WHERE (`id` = 1)', $sql);
    }

    public function testAndWhereCombinesWithAnd(): void
    {
        $sql = (string) Update::create()
            ->table('users')
            ->set('active', false)
            ->where(Expression::binary('a', BinaryOperator::Eq, 1))
            ->andWhere(Expression::binary('b', BinaryOperator::Eq, 2))
        ;

        $this->assertSame(
            'UPDATE `users` SET `active` = FALSE WHERE ((`a` = 1) AND (`b` = 2))',
            $sql
        );
    }

    public function testOrWhereCombinesWithOr(): void
    {
        $sql = (string) Update::create()
            ->table('users')
            ->set('active', false)
            ->where(Expression::binary('a', BinaryOperator::Eq, 1))
            ->orWhere(Expression::binary('b', BinaryOperator::Eq, 2))
        ;

        $this->assertSame(
            'UPDATE `users` SET `active` = FALSE WHERE ((`a` = 1) OR (`b` = 2))',
            $sql
        );
    }

    public function testNullValue(): void
    {
        $sql = (string) Update::create()->table('t')->set('deleted_at', null);

        $this->assertSame('UPDATE `t` SET `deleted_at` = NULL', $sql);
    }

    public function testMultiTableFrom(): void
    {
        $sql = (string) Update::create()
            ->table('users', 'u')
            ->set('name', Expression::ref('a.new_name'))
            ->from('audit', 'a')
            ->where(Expression::binary('u.id', BinaryOperator::Eq, Expression::ref('a.user_id')))
        ;

        $this->assertSame(
            'UPDATE `users` AS `u` SET `name` = `a`.`new_name` FROM `audit` AS `a` '
            . 'WHERE (`u`.`id` = `a`.`user_id`)',
            $sql
        );
    }

    public function testMultipleFromTables(): void
    {
        $sql = (string) Update::create()
            ->table('t')
            ->set('x', 1)
            ->from('a')
            ->from('b', 'b2')
        ;

        $this->assertStringContainsString('FROM `a`, `b` AS `b2`', $sql);
    }

    public function testOrderBy(): void
    {
        $sql = (string) Update::create()
            ->table('users')
            ->set('active', false)
            ->orderBy('id', SortDirection::DESC)
        ;

        $this->assertSame('UPDATE `users` SET `active` = FALSE ORDER BY `id` DESC', $sql);
    }

    public function testLimit(): void
    {
        $sql = (string) Update::create()->table('users')->set('x', 1)->limit(10);

        $this->assertSame('UPDATE `users` SET `x` = 1 LIMIT 10', $sql);
    }

    public function testLimitRejectsNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Update::create()->limit(-1);
    }

    public function testReturningWithColumnNames(): void
    {
        $sql = (string) Update::create()
            ->table('users')
            ->set('x', 1)
            ->returning('id', 'x')
        ;

        $this->assertSame('UPDATE `users` SET `x` = 1 RETURNING `id`, `x`', $sql);
    }

    public function testReturningWithExpressions(): void
    {
        $sql = (string) Update::create()
            ->table('users')
            ->set('x', 1)
            ->returning(Expression::ref('u.id'))
        ;

        $this->assertStringEndsWith('RETURNING `u`.`id`', $sql);
    }

    public function testFullPipelineClauseOrder(): void
    {
        $sql = (string) Update::create()
            ->table('users', 'u')
            ->set('name', Expression::ref('a.name'))
            ->from('audit', 'a')
            ->where(Expression::binary('u.id', BinaryOperator::Eq, Expression::ref('a.user_id')))
            ->orderBy('u.id')
            ->limit(50)
            ->returning('u.id')
        ;

        $this->assertSame(
            'UPDATE `users` AS `u` SET `name` = `a`.`name` FROM `audit` AS `a` '
            . 'WHERE (`u`.`id` = `a`.`user_id`) ORDER BY `u`.`id` ASC LIMIT 50 RETURNING `u`.`id`',
            $sql
        );
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame('UPDATE "t" SET "a" = 1', Update::create()->table('t')->set('a', 1)->toSql(new PostgresDialect()));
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
        $renderer = new class(new DefaultDialect()) extends UpdateRenderer {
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
        $update = Update::create()
            ->table('t')
            ->set('a', 1)
            ->from('o')
            ->where(Expr::raw('TRUE'))
            ->orderBy('a')
            ->limit(2)
            ->returning('id')
        ;

        return [
            'renderAssignments' => ['renderAssignments', [$update], '`a` = 1'],
            'renderFrom' => ['renderFrom', [$update], ' FROM `o`'],
            'renderWhere' => ['renderWhere', [$update], ' WHERE TRUE'],
            'renderOrderBy' => ['renderOrderBy', [$update], ' ORDER BY `a` ASC'],
            'renderReturning' => ['renderReturning', [$update], ' RETURNING `id`'],
        ];
    }

    public function testALimitOfZeroIsAccepted(): void
    {
        $this->assertSame('UPDATE `t` SET `a` = 1 LIMIT 0', (string) Update::create()->table('t')->set('a', 1)->limit(0));
    }

    public function testEveryListRendersWithTheGivenDialect(): void
    {
        $this->assertSame('UPDATE "t" SET "a" = 1 FROM "o" ORDER BY "a" ASC RETURNING "id"', Update::create()->table('t')->set('a', 1)->from('o')->orderBy('a')->returning('id')->toSql(self::doubleQuoting()));
    }

    /**
     * A condition that holds for every row is refused wherever it would reach the WHERE, as an empty
     * `whereEquals()` map is (#74).
     */
    #[DataProvider('everyRow')]
    public function testAConditionThatHoldsForEveryRowIsRefused(callable $add): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The condition holds for every row, as an Expr::and() of no terms does, and on an UPDATE would change every row.');

        $add(Update::create()->table('t')->set('a', 1));
    }

    /**
     * Each way a condition that holds for every row reaches the WHERE.
     *
     * @return iterable<string, array{callable(Update): Update}>
     */
    public static function everyRow(): iterable
    {
        yield 'where()' => [static fn (Update $q): Update => $q->where(Expression::and())];

        yield 'andWhere(), after a condition' => [static fn (Update $q): Update => $q->where(Expression::eq('id', 1))->andWhere(Expression::and())];

        yield 'orWhere(), after a condition' => [static fn (Update $q): Update => $q->where(Expression::eq('id', 1))->orWhere(Expression::and())];

        yield 'an OR that one settles' => [static fn (Update $q): Update => $q->where(Expression::or(Expression::eq('id', 1), Expression::and()))];
    }

    /** A condition that holds for no row is taken, and an empty AND inside a condition drops out (#74). */
    public function testAConditionThatHoldsForNoRowIsTaken(): void
    {
        $this->assertStringEndsWith(' WHERE (1 = 0)', Update::create()->table('t')->set('a', 1)->where(Expression::or())->toSql(new DefaultDialect()));
        $this->assertStringEndsWith(' WHERE (`id` = 1)', Update::create()->table('t')->set('a', 1)->where(Expression::and(Expression::eq('id', 1), Expression::and()))->toSql(new DefaultDialect()));
    }

    /** Each entry of the map is an assignment, as set() adds one (#82). */
    public function testSetAllAssignsEachColumnOfAMap(): void
    {
        $update = Update::create()->table('users')->set('name', 'old');

        $this->assertSame($update, $update->setAll(['name' => 'n', 'email' => Expression::raw('LOWER(email)')]));

        $prepared = $update->where(Expression::eq('id', 1))->prepare(new PostgresDialect());

        $this->assertSame('UPDATE "users" SET "name" = ?, "email" = LOWER(email) WHERE ("id" = ?)', $prepared->sql);
        $this->assertSame(['n', 1], $prepared->parameters);
    }

    /** An empty map adds no assignment, so the statement still refuses to render without one. */
    public function testSetAllOfAnEmptyMapAssignsNothing(): void
    {
        $update = Update::create()->table('users')->setAll([]);

        $this->assertSame([], $update->assignments);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('UPDATE requires at least one SET assignment.');

        $update->toSql(new DefaultDialect());
    }

    public function testSetAllRefusesAKeyThatIsNotAColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("setAll() takes a map of column to value, and key 0 is not a column's name.");

        // @phpstan-ignore argument.type (a list's key is exactly what the guard refuses)
        Update::create()->table('users')->setAll(['n']);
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
