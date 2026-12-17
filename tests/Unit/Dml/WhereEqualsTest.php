<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Update;

/**
 * `whereEquals()` on each builder with a `WHERE`: a map of column to value, every value bound (#83).
 *
 * @internal
 */
#[CoversClass(Select::class)]
#[CoversClass(Update::class)]
#[CoversClass(Delete::class)]
final class WhereEqualsTest extends TestCase
{
    /**
     * The map AND-composes with the condition before it, and binds its values.
     *
     * @param Closure(): (Delete|Select|Update) $builder
     */
    #[DataProvider('builders')]
    public function testTheMapAndComposesWithTheConditionBeforeIt(Closure $builder, string $statement): void
    {
        $prepared = $builder()->where(Expression::gt('id', 0))->whereEquals(['status' => 'open', 'role' => ['a', 'b']])->prepare(new DefaultDialect());

        $this->assertSame("{$statement} WHERE ((`id` > ?) AND ((`status` = ?) AND (`role` IN (?, ?))))", $prepared->sql);
        $this->assertSame([0, 'open', 'a', 'b'], $prepared->parameters);
    }

    /**
     * Each builder, and the statement it renders before its `WHERE`.
     *
     * @return iterable<string, array{Closure(): (Delete|Select|Update), string}>
     */
    public static function builders(): iterable
    {
        yield 'select' => [static fn (): Select => Select::create()->from('t'), 'SELECT * FROM `t`'];

        yield 'update' => [static fn (): Update => Update::create()->table('t')->set('a', Expression::raw('1')), 'UPDATE `t` SET `a` = 1'];

        yield 'delete' => [static fn (): Delete => Delete::create()->from('t'), 'DELETE FROM `t`'];
    }

    /** A map with no column, as a request with no filter gives, adds no condition to a read. */
    public function testAnEmptyMapAddsNoConditionToASelect(): void
    {
        $this->assertSame('SELECT * FROM `t`', (string) Select::create()->from('t')->whereEquals([]));
    }

    /**
     * A write refuses it, since with no condition it would reach every row.
     *
     * @param Closure(): (Delete|Update) $builder
     */
    #[DataProvider('writes')]
    public function testAnEmptyMapIsRefusedByAWrite(Closure $builder, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $builder()->whereEquals([]);
    }

    /**
     * Each write, and how it refuses an empty map.
     *
     * @return iterable<string, array{Closure(): (Delete|Update), string}>
     */
    public static function writes(): iterable
    {
        yield 'update' => [static fn (): Update => Update::create()->table('t')->set('a', 1), 'whereEquals() takes at least one column on an UPDATE, which would otherwise change every row.'];

        yield 'delete' => [static fn (): Delete => Delete::create()->from('t'), 'whereEquals() takes at least one column on a DELETE, which would otherwise remove every row.'];
    }
}
