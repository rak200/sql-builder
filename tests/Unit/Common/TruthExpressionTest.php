<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Truth;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\TruthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Select;

/**
 * An `AND` or an `OR` of no terms, and how such a condition joins others (#74).
 *
 * @internal
 */
#[CoversClass(Truth::class)]
#[CoversClass(TruthExpressionRenderer::class)]
#[CoversClass(Expression::class)]
final class TruthExpressionTest extends TestCase
{
    public function testAnAndOfNoTermsHoldsForEveryRow(): void
    {
        $empty = Expression::and();

        $this->assertInstanceOf(Truth::class, $empty);
        $this->assertTrue($empty->holds);
        $this->assertSame('(1 = 1)', (string) $empty);
    }

    public function testAnOrOfNoTermsHoldsForNoRow(): void
    {
        $empty = Expression::or();

        $this->assertInstanceOf(Truth::class, $empty);
        $this->assertFalse($empty->holds);
        $this->assertSame('(1 = 0)', (string) $empty);
    }

    public function testEveryDialectWritesItTheSameWay(): void
    {
        foreach ([new DefaultDialect(), new MariaDbDialect(), new PostgresDialect(), new SqliteDialect()] as $dialect) {
            $this->assertSame('SELECT * FROM t WHERE (1 = 1)', str_replace(['`', '"'], '', Select::create()->from('t')->where(Expression::and())->toSql($dialect)));
            $this->assertSame('SELECT * FROM t WHERE (1 = 0)', str_replace(['`', '"'], '', Select::create()->from('t')->where(Expression::or())->toSql($dialect)));
        }
    }

    /** What changes nothing drops out: an empty AND from an AND, an empty OR from an OR. */
    public function testItDropsOutWhereItChangesNothing(): void
    {
        $a = Expression::eq('a', 1);
        $b = Expression::eq('b', 2);

        $this->assertSame($a, Expression::and(Expression::and(), $a));
        $this->assertSame($a, Expression::or($a, Expression::or()));
        $this->assertSame('((`a` = 1) AND (`b` = 2))', (string) Expression::and($a, Expression::and(), $b));
        $this->assertSame('((`a` = 1) OR (`b` = 2))', (string) Expression::or(Expression::or(), $a, $b));
    }

    /** What settles the whole stands for it: an empty AND in an OR, an empty OR in an AND. */
    public function testItStandsForTheWholeWhereItSettlesIt(): void
    {
        $a = Expression::eq('a', 1);
        $every = Expression::and();
        $none = Expression::or();

        $this->assertSame($every, Expression::or($a, $every, Expression::eq('b', 2)));
        $this->assertSame($none, Expression::and($a, $none));
    }

    public function testConditionsThatAllDropOutLeaveTheEmptyOne(): void
    {
        $and = Expression::and(Expression::and(), Expression::and());
        $or = Expression::or(Expression::or(), Expression::or());

        $this->assertInstanceOf(Truth::class, $and);
        $this->assertTrue($and->holds);
        $this->assertInstanceOf(Truth::class, $or);
        $this->assertFalse($or->holds);
    }

    /** A list of filters may start empty, and gives what joining its filters at once gives. */
    public function testAFilterListMayStartEmpty(): void
    {
        $filters = [Expression::eq('a', 1), Expression::isNull('b'), Expression::gt('c', 2)];
        $built = Expression::and();

        foreach ($filters as $filter) {
            $built = Expression::and($built, $filter);
        }

        $this->assertSame((string) Expression::and(...$filters), (string) $built);
    }

    /** A condition settled whole binds nothing: what dropped out takes its values with it. */
    public function testWhatDropsOutTakesItsValuesWithIt(): void
    {
        $prepared = Select::create()->from('t')->where(Expression::and(Expression::eq('a', 1), Expression::or()))->prepare(new DefaultDialect());

        $this->assertSame('SELECT * FROM `t` WHERE (1 = 0)', $prepared->sql);
        $this->assertSame([], $prepared->parameters);
    }

    public function testAnAliasIsWrittenWhereProjectedOnly(): void
    {
        $this->assertSame('SELECT (1 = 1) AS `matched`', Select::create()->select(new Truth(true)->as('matched'))->toSql(new DefaultDialect()));
        $this->assertSame('SELECT * FROM `t` WHERE (1 = 0)', Select::create()->from('t')->where(new Truth(false)->as('matched'))->toSql(new DefaultDialect()));
    }

    /** Composing a SELECT with one keeps what it means: `x OR TRUE` is every row. */
    public function testASelectComposesItAsAnyCondition(): void
    {
        $dialect = new DefaultDialect();

        $this->assertSame('SELECT * FROM `t` WHERE (`a` = 1)', Select::create()->from('t')->where(Expression::and())->where(Expression::eq('a', 1))->toSql($dialect));
        $this->assertSame('SELECT * FROM `t` WHERE (1 = 1)', Select::create()->from('t')->where(Expression::eq('a', 1))->orWhere(Expression::and())->toSql($dialect));
    }
}
