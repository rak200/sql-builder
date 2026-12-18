<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Prepared;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Enum\Operator\Math as ArithmeticOperator;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Param;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ParameterExpressionRenderer;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;
use Rak200\SqlBuilder\Prepared\Binder;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * @internal
 */
#[CoversClass(Binder::class)]
#[CoversClass(PreparedStatement::class)]
#[CoversClass(Param::class)]
#[CoversClass(ParameterExpressionRenderer::class)]
#[CoversClass(Dialect::class)]
#[CoversClass(Select::class)]
#[CoversClass(Insert::class)]
#[CoversClass(Update::class)]
#[CoversClass(Delete::class)]
#[CoversClass(Merge::class)]
#[CoversClass(Set::class)]
#[CoversClass(Expr::class)]
#[CoversClass(PostgresDialect::class)]
final class PrepareDmlTest extends TestCase
{
    public function testSelectWhereBindsScalarValue(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, 42))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame('SELECT * FROM `users` WHERE (`id` = ?)', $stmt->sql);
        $this->assertSame([42], $stmt->parameters);
    }

    public function testSelectWhereOnPostgresUsesAQuestionMark(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, 42))
            ->prepare(new PostgresDialect())
        ;

        $this->assertSame('SELECT * FROM "users" WHERE ("id" = ?)', $stmt->sql);
        $this->assertSame([42], $stmt->parameters);
    }

    public function testInsertMultiRowAppendsEachValueAsAnonymousPlaceholder(): void
    {
        $stmt = Insert::create()
            ->into('users')
            ->columns('name', 'age')
            ->values('alice', 30)
            ->values('bob', 25)
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'INSERT INTO `users` (`name`, `age`) VALUES (?, ?), (?, ?)',
            $stmt->sql
        );
        $this->assertSame(['alice', 30, 'bob', 25], $stmt->parameters);
    }

    public function testUpdateSetCollectsValuesInOrder(): void
    {
        $stmt = Update::create()
            ->table('users')
            ->set('name', 'alice')
            ->set('age', 30)
            ->where(Expression::binary('id', BinaryOperator::Eq, 5))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'UPDATE `users` SET `name` = ?, `age` = ? WHERE (`id` = ?)',
            $stmt->sql
        );
        $this->assertSame(['alice', 30, 5], $stmt->parameters);
    }

    public function testDeleteWhereBindsScalar(): void
    {
        $stmt = Delete::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, 5))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame('DELETE FROM `users` WHERE (`id` = ?)', $stmt->sql);
        $this->assertSame([5], $stmt->parameters);
    }

    public function testRawExpressionStaysVerbatimInBindMode(): void
    {
        $stmt = Update::create()
            ->table('users')
            ->set('updated_at', Expression::raw('NOW()'))
            ->set('age', 30)
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'UPDATE `users` SET `updated_at` = NOW(), `age` = ?',
            $stmt->sql
        );
        $this->assertSame([30], $stmt->parameters);
    }

    public function testLimitAndOffsetStayInlinedAsIntegers(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Gt, 0))
            ->limit(10)
            ->offset(20)
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'SELECT * FROM `users` WHERE (`id` > ?) LIMIT 10 OFFSET 20',
            $stmt->sql
        );
        $this->assertSame([0], $stmt->parameters);
    }

    public function testExistsSubqueryPropagatesBinder(): void
    {
        $inner = Select::create()
            ->from('orders')
            ->where(Expression::binary('user_id', BinaryOperator::Eq, 7))
        ;

        $stmt = Select::create()
            ->from('users')
            ->where(Expression::exists($inner))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'SELECT * FROM `users` WHERE EXISTS (SELECT * FROM `orders` WHERE (`user_id` = ?))',
            $stmt->sql
        );
        $this->assertSame([7], $stmt->parameters);
    }

    public function testCaseExpressionBranchesBindLiterals(): void
    {
        $case = Expression::case()
            ->when(Expression::binary('age', BinaryOperator::Lt, 18), 'minor')
            ->when(Expression::binary('age', BinaryOperator::Lt, 65), 'adult')
            ->else('senior')
        ;

        $stmt = Select::create()
            ->select($case->as('bucket'))
            ->from('users')
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'SELECT CASE WHEN (`age` < ?) THEN ? WHEN (`age` < ?) THEN ? ELSE ? END AS `bucket` FROM `users`',
            $stmt->sql
        );
        $this->assertSame([18, 'minor', 65, 'adult', 'senior'], $stmt->parameters);
    }

    public function testPostgresPositionalKeyDuplicatesValuePerOccurrence(): void
    {
        $stmt = Select::create()
            ->select(Expression::param(1, 'P')->as('price'))
            ->select(Expression::param(2, 'Q')->as('qtd'))
            ->select(
                Expression::binary(
                    Expression::param(1, 'P'),
                    ArithmeticOperator::Mul,
                    Expression::param(2, 'Q')
                )->as('total')
            )
            ->prepare(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT ? AS "price", ? AS "qtd", (? * ?) AS "total"',
            $stmt->sql
        );
        $this->assertSame(['P', 'Q', 'P', 'Q'], $stmt->parameters);
    }

    public function testPostgresHandsOutTheDefaultBinder(): void
    {
        $this->assertSame(Binder::class, new PostgresDialect()->newBinder()::class);
    }

    public function testPostgresRepeatsANamedKeyAsTwoPlaceholders(): void
    {
        $stmt = Select::create()
            ->from('orders')
            ->where(
                Expression::and(
                    Expression::binary('user_id', BinaryOperator::Eq, Expression::param('uid', 7)),
                    Expression::binary('owner_id', BinaryOperator::Eq, Expression::param('uid'))
                )
            )
            ->prepare(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT * FROM "orders" WHERE (("user_id" = ?) AND ("owner_id" = ?))',
            $stmt->sql
        );
        $this->assertSame([7, 7], $stmt->parameters);
        $this->assertSame(['uid' => [0, 1]], $stmt->positions);
    }

    public function testMariaDbPositionalKeyDuplicatesValuePerOccurrence(): void
    {
        $stmt = Select::create()
            ->select(Expression::param(1, 'P')->as('price'))
            ->select(Expression::param(2, 'Q')->as('qtd'))
            ->select(
                Expression::binary(
                    Expression::param(1, 'P'),
                    ArithmeticOperator::Mul,
                    Expression::param(2, 'Q')
                )->as('total')
            )
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'SELECT ? AS `price`, ? AS `qtd`, (? * ?) AS `total`',
            $stmt->sql
        );
        $this->assertSame(['P', 'Q', 'P', 'Q'], $stmt->parameters);
    }

    public function testANamedKeyCarriesItsDefaultIntoEveryPlaceholder(): void
    {
        $stmt = Select::create()
            ->from('orders')
            ->where(
                Expression::and(
                    Expression::binary('user_id', BinaryOperator::Eq, Expression::param('uid', 7)),
                    Expression::binary('owner_id', BinaryOperator::Eq, Expression::param('uid', 7))
                )
            )
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'SELECT * FROM `orders` WHERE ((`user_id` = ?) AND (`owner_id` = ?))',
            $stmt->sql
        );
        $this->assertSame([7, 7], $stmt->parameters);
        $this->assertSame(['uid' => [0, 1]], $stmt->positions);
    }

    public function testJoinWithSixPostgresPlaceholders(): void
    {
        $stmt = Select::create()
            ->from('users', 'u')
            ->join('orders', 'o', Expression::binary('u.id', BinaryOperator::Eq, 'o.user_id'))
            ->where(Expression::and(
                Expression::binary('u.active', BinaryOperator::Eq, Expression::val(true)),
                Expression::binary('u.country', BinaryOperator::Eq, Expression::val('BR')),
                Expression::binary('o.total', BinaryOperator::Gt, Expression::val(100)),
                Expression::binary('o.status', BinaryOperator::Ne, Expression::val('cancelled')),
                Expression::binary('o.created', BinaryOperator::Ge, Expression::val('2024-01-01')),
                Expression::binary('o.region', BinaryOperator::Eq, Expression::val('south')),
            ))
            ->prepare(new PostgresDialect())
        ;

        $this->assertSame(6, substr_count($stmt->sql, '?'));
        $this->assertStringNotContainsString('$', $stmt->sql);
        $this->assertSame(
            [true, 'BR', 100, 'cancelled', '2024-01-01', 'south'],
            $stmt->parameters
        );
    }

    public function testParameterExpressionWithoutBinderThrows(): void
    {
        $expr = Expression::param('p');

        $this->expectException(LogicException::class);
        (string) $expr;
    }

    public function testToStringStillInlinesValuesAfterPrepareOnSameSingleton(): void
    {
        // Ensure withBinder() did not mutate the shared default singleton.
        $select = Select::create()
            ->from('t')
            ->where(Expression::binary('id', BinaryOperator::Eq, 1))
        ;

        $select->prepare(Dialect::default());

        $this->assertSame(
            'SELECT * FROM `t` WHERE (`id` = 1)',
            (string) $select
        );
    }

    public function testDefaultValueOnParameterExpressionIsBound(): void
    {
        $stmt = Select::create()
            ->from('t')
            ->where(Expression::binary('id', BinaryOperator::Eq, Expression::param('id', 99)))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame('SELECT * FROM `t` WHERE (`id` = ?)', $stmt->sql);
        $this->assertSame([99], $stmt->parameters);
    }

    public function testARepeatedIntegerKeyCarriesItsFirstValue(): void
    {
        // #29: the second appearance of key 0 used to bind its own default, null, and match nothing.
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, Expression::param(0, 1)))
            ->andWhere(Expression::binary('owner_id', BinaryOperator::Eq, Expression::param(0)))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame([1, 1], $stmt->parameters);
        $this->assertSame([0 => [0, 1]], $stmt->positions);
    }

    public function testANamedKeyAndAnInlineValueShareAStatement(): void
    {
        // #29: `:id` beside `?` was refused by MariaDB and PostgreSQL and bound wrongly by SQLite.
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, Expression::param('id', 1)))
            ->andWhere(Expression::binary('email', BinaryOperator::Eq, Expression::val('ana@example.test')))
            ->andWhere(Expression::binary('parent_id', BinaryOperator::Eq, Expression::param('id')))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'SELECT * FROM `users` WHERE (((`id` = ?) AND (`email` = ?)) AND (`parent_id` = ?))',
            $stmt->sql
        );
        $this->assertSame([1, 'ana@example.test', 1], $stmt->parameters);
        $this->assertSame(['id' => [0, 2]], $stmt->positions);
    }

    public function testBindRebindsEveryPlaceholderOfAKey(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, Expression::param('id', 1)))
            ->andWhere(Expression::binary('email', BinaryOperator::Eq, Expression::val('ana@example.test')))
            ->andWhere(Expression::binary('parent_id', BinaryOperator::Eq, Expression::param('id')))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame([42, 'ana@example.test', 42], $stmt->bind('id', 42)->parameters);
    }

    public function testAParameterOutsidePrepareIsRefusedWithTheWayOut(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ParameterExpression can only be rendered through prepare(); use Expression::val() or inline scalars for __toString().');

        (string) Expr::param('id');
    }

    /** @param Closure(DateTimeImmutable, Dialect): PreparedStatement $prepare */
    #[DataProvider('statements')]
    public function testEveryStatementConvertsItsValuesWithTheDialectItIsPreparedFor(Closure $prepare): void
    {
        $at = new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('-03:00'));

        $this->assertSame(['2026-12-16 10:00:00-03:00'], $prepare($at, new Postgres15Dialect())->parameters);
        $this->assertSame(['2026-12-16 10:00:00'], $prepare($at, new DefaultDialect())->parameters);
    }

    /**
     * Every statement knows where its placeholder sits, and writes its value there for a reader, as
     * the dialect it is prepared for writes one inline (#84).
     *
     * @param Closure(DateTimeImmutable, Dialect): PreparedStatement $prepare
     */
    #[DataProvider('statements')]
    public function testEveryStatementWritesItsValueForAReader(Closure $prepare): void
    {
        $prepared = $prepare(new DateTimeImmutable('2026-12-16 10:00:00', new DateTimeZone('-03:00')), new Postgres15Dialect());

        $this->assertSame(1, substr_count($prepared->sql, '?'), 'one placeholder, and no other question mark');
        $this->assertSame(str_replace('?', "'2026-12-16 10:00:00-03:00'", $prepared->sql), $prepared->toDebugSql());
    }

    /** @return iterable<string, array{Closure(DateTimeImmutable, Dialect): PreparedStatement}> */
    public static function statements(): iterable
    {
        yield 'SELECT' => [static fn (DateTimeImmutable $at, Dialect $dialect): PreparedStatement => Select::create()->from('t')->where(Expr::eq('at', $at))->prepare($dialect)];

        yield 'INSERT' => [static fn (DateTimeImmutable $at, Dialect $dialect): PreparedStatement => Insert::create()->into('t')->columns('at')->values($at)->prepare($dialect)];

        yield 'UPDATE' => [static fn (DateTimeImmutable $at, Dialect $dialect): PreparedStatement => Update::create()->table('t')->set('at', $at)->prepare($dialect)];

        yield 'DELETE' => [static fn (DateTimeImmutable $at, Dialect $dialect): PreparedStatement => Delete::create()->from('t')->where(Expr::eq('at', $at))->prepare($dialect)];

        yield 'MERGE' => [static fn (DateTimeImmutable $at, Dialect $dialect): PreparedStatement => Merge::create()->into('t')->using('s')->on(Expr::eqColumn('t.id', 's.id'))->whenMatchedUpdate(['at' => $at])->prepare($dialect)];

        yield 'a set operation' => [static fn (DateTimeImmutable $at, Dialect $dialect): PreparedStatement => Set::create(Select::create()->from('t')->where(Expr::eq('at', $at)))->union(Select::create()->from('u'))->prepare($dialect)];

        yield 'an expression' => [static fn (DateTimeImmutable $at, Dialect $dialect): PreparedStatement => Expr::eq('at', $at)->prepare($dialect)];
    }
}
