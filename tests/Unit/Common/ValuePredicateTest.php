<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Binary as BinaryExpression;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\BinaryExpressionRenderer;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Prepared\Binder;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * The value predicates, whose second operand is always a value, and the operators they rest on.
 *
 * @internal
 */
#[CoversClass(Expression::class)]
#[CoversClass(BinaryExpressionRenderer::class)]
#[CoversClass(Binder::class)]
#[CoversClass(PreparedStatement::class)]
final class ValuePredicateTest extends TestCase
{
    /** @param Closure(): BinaryExpression $predicate */
    #[DataProvider('inlineProvider')]
    public function testAPredicateRendersInline(Closure $predicate, string $expected): void
    {
        $this->assertSame($expected, (string) $predicate());
    }

    /** @return array<string, array{Closure(): BinaryExpression, string}> */
    public static function inlineProvider(): array
    {
        return [
            'eq' => [static fn () => Expression::eq('a', 1), '(`a` = 1)'],
            'ne' => [static fn () => Expression::ne('a', 1), '(`a` <> 1)'],
            'lt' => [static fn () => Expression::lt('a', 1), '(`a` < 1)'],
            'le' => [static fn () => Expression::le('a', 1), '(`a` <= 1)'],
            'gt' => [static fn () => Expression::gt('a', 1), '(`a` > 1)'],
            'ge' => [static fn () => Expression::ge('a', 1), '(`a` >= 1)'],
            'like' => [static fn () => Expression::like('name', 'A%'), "(`name` LIKE 'A%')"],
            'not like' => [static fn () => Expression::notLike('name', 'A%'), "(`name` NOT LIKE 'A%')"],
            'in' => [static fn () => Expression::in('role', ['admin', 'editor']), "(`role` IN ('admin', 'editor'))"],
            'not in' => [static fn () => Expression::notIn('id', [1, 2]), '(`id` NOT IN (1, 2))'],
            'between' => [static fn () => Expression::between('age', 18, 65), '(`age` BETWEEN 18 AND 65)'],
            'not between' => [static fn () => Expression::notBetween('age', 18, 65), '(`age` NOT BETWEEN 18 AND 65)'],
            'is null' => [static fn () => Expression::isNull('deleted_at'), '(`deleted_at` IS NULL)'],
            'is not null' => [static fn () => Expression::isNotNull('deleted_at'), '(`deleted_at` IS NOT NULL)'],
            'eq with null' => [static fn () => Expression::eq('deleted_at', null), '(`deleted_at` IS NULL)'],
            'ne with null' => [static fn () => Expression::ne('deleted_at', null), '(`deleted_at` IS NOT NULL)'],
            'a string is a value' => [static fn () => Expression::eq('reset_token', 'reset_token'), "(`reset_token` = 'reset_token')"],
            'an expression is used as it is' => [static fn () => Expression::eq('a', Expression::ref('b')), '(`a` = `b`)'],
            'any expression as the column' => [static fn () => Expression::eq(Expression::func('LOWER', 'email'), 'a@b.c'), "(LOWER(`email`) = 'a@b.c')"],
            'two columns' => [static fn () => Expression::eqColumn('o.user_id', 'u.id'), '(`o`.`user_id` = `u`.`id`)'],
            'an expression as the list' => [static fn () => Expression::in('id', Expression::raw('(1, 2)')), '(`id` IN (1, 2))'],
            'an empty list' => [static fn () => Expression::in('id', []), '(1 = 0)'],
            'an empty excluded list' => [static fn () => Expression::notIn('id', []), '(1 = 1)'],
        ];
    }

    /**
     * @param Closure(): BinaryExpression $predicate
     * @param list<mixed>                 $parameters
     */
    #[DataProvider('boundProvider')]
    public function testAPredicateBindsItsValues(Closure $predicate, string $where, array $parameters): void
    {
        $prepared = Select::create()->from('t')->where($predicate())->prepare(new DefaultDialect());

        $this->assertSame('SELECT * FROM `t` WHERE ' . $where, $prepared->sql);
        $this->assertSame($parameters, $prepared->parameters);
    }

    /** @return array<string, array{Closure(): BinaryExpression, string, list<mixed>}> */
    public static function boundProvider(): array
    {
        return [
            'a string is bound, never read as a column' => [static fn () => Expression::eq('reset_token', 'reset_token'), '(`reset_token` = ?)', ['reset_token']],
            'one placeholder per item' => [static fn () => Expression::in('status', ['new', 'paid']), '(`status` IN (?, ?))', ['new', 'paid']],
            'an excluded list' => [static fn () => Expression::notIn('id', [3]), '(`id` NOT IN (?))', [3]],
            'both bounds' => [static fn () => Expression::between('day', '2026-01-01', '2026-12-31'), '(`day` BETWEEN ? AND ?)', ['2026-01-01', '2026-12-31']],
            'both bounds, excluded' => [static fn () => Expression::notBetween('n', 1, 9), '(`n` NOT BETWEEN ? AND ?)', [1, 9]],
            'a pattern' => [static fn () => Expression::like('name', 'A%'), '(`name` LIKE ?)', ['A%']],
            'IS NULL stays a keyword' => [static fn () => Expression::isNull('deleted_at'), '(`deleted_at` IS NULL)', []],
            'IS NOT NULL stays a keyword' => [static fn () => Expression::isNotNull('deleted_at'), '(`deleted_at` IS NOT NULL)', []],
            'the left operand binds before the list' => [static fn () => Expression::in(Expression::val(9), [1, 2]), '(? IN (?, ?))', [9, 1, 2]],
            'an empty list binds nothing, its left operand included' => [static fn () => Expression::in(Expression::val(5), []), '(1 = 0)', []],
        ];
    }

    public function testAListItemThatIsAnExpressionKeepsItsKey(): void
    {
        $prepared = Select::create()->from('t')->where(Expression::in('id', [Expression::param('first', 1), 2]))->prepare(new DefaultDialect());

        $this->assertSame('SELECT * FROM `t` WHERE (`id` IN (?, ?))', $prepared->sql);
        $this->assertSame([7, 2], $prepared->bind('first', 7)->parameters);
    }

    public function testASelectBecomesASubquery(): void
    {
        $select = Select::create()->select('user_id')->from('orders');

        $this->assertSame('(`id` IN (SELECT `user_id` FROM `orders`))', (string) Expression::in('id', $select));
        $this->assertSame('(`id` = (SELECT `user_id` FROM `orders`))', (string) Expression::eq('id', $select));
    }

    public function testThePredicatesBindTheSameShapeOnEveryDialect(): void
    {
        $where = Expression::and(Expression::in('id', [1, 2]), Expression::isNull('d'), Expression::between('n', 3, 4));
        $postgres = Select::create()->from('t')->where($where)->prepare(new PostgresDialect());
        $mariaDb = Select::create()->from('t')->where($where)->prepare(new MariaDbDialect());

        $this->assertSame('SELECT * FROM "t" WHERE ((("id" IN (?, ?)) AND ("d" IS NULL)) AND ("n" BETWEEN ? AND ?))', $postgres->sql);
        $this->assertSame('SELECT * FROM `t` WHERE (((`id` IN (?, ?)) AND (`d` IS NULL)) AND (`n` BETWEEN ? AND ?))', $mariaDb->sql);
        $this->assertSame([1, 2, 3, 4], $postgres->parameters);
        $this->assertSame([1, 2, 3, 4], $mariaDb->parameters);
    }

    public function testAnEmptyListKeepsItsAliasWhereProjected(): void
    {
        $this->assertSame('SELECT (1 = 0) AS `none`', Select::create()->select(Expression::in('id', [])->as('none'))->toSql(new DefaultDialect()));
    }

    #[DataProvider('keywordProvider')]
    public function testIsKeepsItsKeywordUnderPrepare(BinaryOperator $operator, ?bool $value, string $where): void
    {
        $prepared = Select::create()->from('t')->where(Expression::binary('a', $operator, $value))->prepare(new MariaDbDialect());

        $this->assertSame('SELECT * FROM `t` WHERE ' . $where, $prepared->sql);
        $this->assertSame([], $prepared->parameters);
    }

    /** @return array<string, array{BinaryOperator, ?bool, string}> */
    public static function keywordProvider(): array
    {
        return [
            'IS NULL' => [BinaryOperator::Is, null, '(`a` IS NULL)'],
            'IS TRUE' => [BinaryOperator::Is, true, '(`a` IS TRUE)'],
            'IS FALSE' => [BinaryOperator::Is, false, '(`a` IS FALSE)'],
            'IS NOT TRUE' => [BinaryOperator::IsNot, true, '(`a` IS NOT TRUE)'],
        ];
    }

    public function testIsTakesAnyOtherOperandAsUsual(): void
    {
        $prepared = Select::create()->from('t')->where(Expression::binary('a', BinaryOperator::Is, Expression::val('x')))->prepare(new DefaultDialect());

        $this->assertSame('SELECT * FROM `t` WHERE (`a` IS ?)', $prepared->sql);
        $this->assertSame(['x'], $prepared->parameters);
        $this->assertSame('(`a` IS `b`)', (string) Expression::binary('a', BinaryOperator::Is, 'b'));
        $this->assertSame('(`a` IS UNKNOWN)', (string) Expression::binary('a', BinaryOperator::Is, Expression::raw('UNKNOWN')));
    }

    public function testABooleanStaysBoundUnderAnyOtherOperator(): void
    {
        $prepared = Select::create()->from('t')->where(Expression::binary('flag', BinaryOperator::Eq, true))->prepare(new DefaultDialect());

        $this->assertSame('SELECT * FROM `t` WHERE (`flag` = ?)', $prepared->sql);
        $this->assertSame([true], $prepared->parameters);
    }

    public function testInTakesAPhpArrayAsAList(): void
    {
        $prepared = Select::create()->from('t')->where(Expression::binary('id', BinaryOperator::In, [1, 2]))->prepare(new PostgresDialect());

        $this->assertSame('SELECT * FROM "t" WHERE ("id" IN (?, ?))', $prepared->sql);
        $this->assertSame([1, 2], $prepared->parameters);
        $this->assertSame("(`role` IN ('a', 'b'))", (string) Expression::binary('role', BinaryOperator::In, Expression::val(['a', 'b'])));
    }

    public function testBetweenTakesItsBoundsAsAnAnd(): void
    {
        $bounds = Expression::and(Expression::val(1), Expression::val(5));
        $prepared = Select::create()->from('t')->where(Expression::binary('x', BinaryOperator::Between, $bounds))->prepare(new PostgresDialect());

        $this->assertSame('SELECT * FROM "t" WHERE ("x" BETWEEN ? AND ?)', $prepared->sql);
        $this->assertSame([1, 5], $prepared->parameters);
    }

    public function testBetweenTakesAnyOtherOperandAsUsual(): void
    {
        $this->assertSame('(`x` BETWEEN 1 AND 5)', (string) Expression::binary('x', BinaryOperator::Between, Expression::raw('1 AND 5')));
    }

    public function testAnAndKeepsItsParenthesesUnderAnyOtherOperator(): void
    {
        $this->assertSame('(`flag` = (`a` AND `b`))', (string) Expression::binary('flag', BinaryOperator::Eq, Expression::and(Expression::ref('a'), Expression::ref('b'))));
    }

    public function testAnArrayOutsideAListIsRefusedWhenBound(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An array cannot be bound to one placeholder; Expr::in() renders a list with one placeholder per item.');

        Select::create()->from('t')->where(Expression::binary('id', BinaryOperator::Eq, [1, 2]))->prepare(new DefaultDialect());
    }

    public function testAnArrayParameterIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Select::create()->from('t')->where(Expression::eq('id', Expression::param('ids', [1, 2])))->prepare(new DefaultDialect());
    }

    public function testRebindingAKeyToAnArrayIsRefused(): void
    {
        $prepared = Select::create()->from('t')->where(Expression::eq('id', Expression::param('id', 1)))->prepare(new DefaultDialect());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An array cannot be bound to one placeholder; Expr::in() renders a list with one placeholder per item.');

        $prepared->bind('id', [1, 2]);
    }

    /** Each value binds: a list as `IN`, `null` as `IS NULL`, an expression as it is, joined with `AND` (#83). */
    public function testEqualsMatchesEachColumnWithItsValue(): void
    {
        $prepared = Select::create()->from('t')->where(Expression::equals([
            'status' => 'open',
            'role' => ['admin', 'editor'],
            'deleted_at' => null,
            'team_id' => Expression::param('team', 7),
        ]))->prepare(new DefaultDialect());

        $this->assertSame('SELECT * FROM `t` WHERE ((((`status` = ?) AND (`role` IN (?, ?))) AND (`deleted_at` IS NULL)) AND (`team_id` = ?))', $prepared->sql);
        $this->assertSame(['open', 'admin', 'editor', 7], $prepared->parameters);
    }

    public function testEqualsOfOneColumnIsItsPredicateAlone(): void
    {
        $this->assertSame("(`status` = 'open')", (string) Expression::equals(['status' => 'open']));
    }

    /** A string is a value under a key, never a column, and an empty list matches no row. */
    public function testEqualsTakesAStringAsAValueAndAnEmptyListAsNoRow(): void
    {
        $this->assertSame("((`a` = 'b') AND (1 = 0))", (string) Expression::equals(['a' => 'b', 'c' => []]));
    }

    public function testEqualsRefusesAnEmptyMap(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('equals() takes at least one column.');

        Expression::equals([]);
    }

    public function testEqualsRefusesAKeyThatIsNotAColumnsName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("equals() takes a map of column to value, and key 1 is not a column's name.");

        // @phpstan-ignore argument.type (a list's key is exactly what the guard refuses)
        Expression::equals(['a' => 1, 1 => 'b']);
    }

    /** A choice the list allows stands for its column or expression, a string key or an integer one (#85). */
    public function testPickTakesWhatAnAllowedChoiceStandsFor(): void
    {
        $total = Expression::raw('SUM(`amount`)');
        $allowed = ['name' => 'u.name', 'total' => $total, 7 => 'u.id'];

        $this->assertSame('u.name', Expression::pick('name', $allowed));
        $this->assertSame($total, Expression::pick('total', $allowed));
        $this->assertSame('u.id', Expression::pick(7, $allowed));
        $this->assertSame('u.id', Expression::pick('7', $allowed));
    }

    /**
     * Any other input stands for the default: a key the list lacks, or no string or integer at all.
     */
    #[DataProvider('unchosen')]
    public function testPickGivesTheDefaultForAnyOtherInput(mixed $input): void
    {
        $this->assertSame('u.id', Expression::pick($input, ['name' => 'u.name'], 'u.id'));
    }

    /**
     * Each input that is no choice of `['name' => …]`.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function unchosen(): iterable
    {
        yield 'a key the list lacks' => ['password_hash'];

        yield 'no input' => [null];

        yield 'a list' => [['name']];

        yield 'a float' => [1.5];

        yield 'a column the list stands for' => ['u.name'];
    }

    public function testPickRefusesAnyOtherInputWithNoDefault(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The input is none of the choices allowed: name, joined.');

        Expression::pick('password_hash', ['name' => 'u.name', 'joined' => 'u.created_at']);
    }
}
