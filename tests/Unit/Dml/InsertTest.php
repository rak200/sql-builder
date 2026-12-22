<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\InsertRenderer;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;

/**
 * @internal
 */
#[CoversClass(Insert::class)]
#[CoversClass(InsertRenderer::class)]
final class InsertTest extends TestCase
{
    public function testRequiresTargetTable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) Insert::create()->values('x');
    }

    public function testRequiresValuesOrSelect(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) Insert::create()->into('t');
    }

    public function testValuesWithoutColumns(): void
    {
        $sql = (string) Insert::create()->into('users')->values(1, 'Alice');

        $this->assertSame("INSERT INTO `users` VALUES (1, 'Alice')", $sql);
    }

    public function testValuesWithColumns(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(1, 'Alice')
        ;

        $this->assertSame("INSERT INTO `users` (`id`, `name`) VALUES (1, 'Alice')", $sql);
    }

    public function testMultiRowValues(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(1, 'Alice')
            ->values(2, 'Bob')
        ;

        $this->assertSame(
            "INSERT INTO `users` (`id`, `name`) VALUES (1, 'Alice'), (2, 'Bob')",
            $sql
        );
    }

    public function testValueCountMustMatchDeclaredColumns(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Insert::create()->into('users')->columns('id', 'name')->values(1);
    }

    public function testSubsequentRowsMustMatchFirstRowArityWhenColumnsUndeclared(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Insert::create()->into('users')->values(1, 'a')->values(1, 'a', 'b');
    }

    public function testExpressionsPassThroughUnquoted(): void
    {
        $sql = (string) Insert::create()
            ->into('events')
            ->columns('type', 'created_at')
            ->values('login', Expression::raw('NOW()'))
        ;

        $this->assertSame(
            "INSERT INTO `events` (`type`, `created_at`) VALUES ('login', NOW())",
            $sql
        );
    }

    public function testNullAndBooleanValues(): void
    {
        $sql = (string) Insert::create()
            ->into('t')
            ->values(null, true, false)
        ;

        $this->assertSame('INSERT INTO `t` VALUES (NULL, TRUE, FALSE)', $sql);
    }

    public function testInsertFromSelect(): void
    {
        $source = Select::create()->select('id', 'name')->from('users');
        $sql = (string) Insert::create()
            ->into('users_archive')
            ->columns('id', 'name')
            ->select($source)
        ;

        $this->assertSame("INSERT INTO `users_archive` (`id`, `name`) {$source}", $sql);
    }

    public function testInsertFromSelectWithoutExplicitColumns(): void
    {
        $source = Select::create()->select('*')->from('users');
        $sql = (string) Insert::create()->into('users_archive')->select($source);

        $this->assertSame("INSERT INTO `users_archive` {$source}", $sql);
    }

    public function testValuesAfterSelectThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Insert::create()
            ->into('t')
            ->select(Select::create()->select('1'))
            ->values(1)
        ;
    }

    public function testSelectAfterValuesThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Insert::create()
            ->into('t')
            ->values(1)
            ->select(Select::create()->select('1'))
        ;
    }

    public function testOnDuplicateKeyUpdateWithScalarValue(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'email')
            ->values(1, 'a@b.com')
            ->onDuplicateKeyUpdate('email', 'fallback@b.com')
        ;

        $this->assertSame(
            "INSERT INTO `users` (`id`, `email`) VALUES (1, 'a@b.com') ON DUPLICATE KEY UPDATE `email` = 'fallback@b.com'",
            $sql
        );
    }

    public function testOnDuplicateKeyUpdateWithExpression(): void
    {
        $sql = (string) Insert::create()
            ->into('counters')
            ->columns('id', 'count')
            ->values(1, 1)
            ->onDuplicateKeyUpdate('count', Expression::raw('count + 1'))
        ;

        $this->assertStringEndsWith('ON DUPLICATE KEY UPDATE `count` = count + 1', $sql);
    }

    public function testOnDuplicateKeyUpdateMultipleAssignments(): void
    {
        $sql = (string) Insert::create()
            ->into('t')
            ->values(1, 'a')
            ->onDuplicateKeyUpdate('a', 'x')
            ->onDuplicateKeyUpdate('b', Expression::raw('NOW()'))
        ;

        $this->assertStringContainsString("ON DUPLICATE KEY UPDATE `a` = 'x', `b` = NOW()", $sql);
    }

    public function testOnDuplicateKeyUpdateOverridesSameColumn(): void
    {
        $sql = (string) Insert::create()
            ->into('t')
            ->values(1)
            ->onDuplicateKeyUpdate('a', 1)
            ->onDuplicateKeyUpdate('a', 2)
        ;

        $this->assertStringEndsWith('ON DUPLICATE KEY UPDATE `a` = 2', $sql);
    }

    public function testReturningWithColumnNames(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('email')
            ->values('a@b.com')
            ->returning('id', 'created_at')
        ;

        $this->assertSame(
            "INSERT INTO `users` (`email`) VALUES ('a@b.com') RETURNING `id`, `created_at`",
            $sql
        );
    }

    public function testReturningWithExpressions(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->values(1)
            ->returning(Expression::raw('id'), Expression::ref('email'))
        ;

        $this->assertStringEndsWith('RETURNING id, `email`', $sql);
    }

    public function testFullPipelineWithOnDuplicateAndReturning(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'email')
            ->values(1, 'a@b.com')
            ->onDuplicateKeyUpdate('email', Expression::raw('VALUES(email)'))
            ->returning('id')
        ;

        $this->assertSame(
            "INSERT INTO `users` (`id`, `email`) VALUES (1, 'a@b.com') "
            . 'ON DUPLICATE KEY UPDATE `email` = VALUES(email) RETURNING `id`',
            $sql
        );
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
        $renderer = new class(new DefaultDialect()) extends InsertRenderer {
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
        $insert = Insert::create()
            ->into('t')
            ->columns('a', 'b')
            ->values(1, 2)
            ->onDuplicateKeyUpdate('a', Expr::raw('VALUES(a)'))
            ->returning('id')
        ;

        return [
            'renderColumnList' => ['renderColumnList', [$insert], ' (`a`, `b`)'],
            'renderSource' => ['renderSource', [$insert], 'VALUES (1, 2)'],
            'renderRows' => ['renderRows', [$insert], '(1, 2)'],
            'renderOnDuplicateKeyUpdate' => ['renderOnDuplicateKeyUpdate', [$insert], ' ON DUPLICATE KEY UPDATE `a` = VALUES(a)'],
            'renderReturning' => ['renderReturning', [$insert], ' RETURNING `id`'],
        ];
    }

    public function testRowsAndReturningRenderWithTheGivenDialect(): void
    {
        $this->assertSame('INSERT INTO "t" ("a") VALUES ("x"."y") RETURNING "id"', Insert::create()->into('t')->columns('a')->values(Expression::ref('x.y'))->returning('id')->toSql(new PostgresDialect()));
    }

    public function testOnConflictWhereFiltersTheUpdate(): void
    {
        $this->assertSame('INSERT INTO `t` (`a`) VALUES (1) ON CONFLICT (`a`) DO UPDATE SET `a` = 1 WHERE TRUE', (string) Insert::create()->into('t')->columns('a')->values(1)->onConflict('a')->doUpdate(['a' => Expression::raw('1')])->onConflictWhere(Expression::raw('TRUE')));
    }

    public function testConflictColumnsAreKeptAsAList(): void
    {
        $this->assertSame(['a', 'b'], Insert::create()->into('t')->onConflict(['k' => 'a', 'l' => 'b'])->conflictColumns);
    }

    public function testOnConflictWhereBeforeAResolutionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('onConflictWhere() applies only to doUpdate() resolutions.');

        Insert::create()->into('t')->onConflict('a')->onConflictWhere(Expression::raw('TRUE'));
    }

    public function testValuesPassedByNameAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('INSERT values() takes its values in column order; a named argument would not be matched to its column.');

        Insert::create()->into('t')->columns('b', 'a')->values(...['a' => 1, 'b' => 2]);
    }

    /** The columns come from the keys, and each row follows the list whatever its own order (#82). */
    public function testRowsTakeTheColumnsFromTheKeys(): void
    {
        $insert = Insert::create()->into('users');

        $this->assertSame($insert, $insert->rows([['id' => 1, 'email' => 'a@x'], ['email' => 'b@x', 'id' => 2]]));
        $this->assertSame('INSERT INTO `users` (`id`, `email`) VALUES (1, \'a@x\'), (2, \'b@x\')', (string) $insert);
        $this->assertSame(['id', 'email'], $insert->columns);
    }

    /** Named columns set the order the rows follow, and positional rows may come before. */
    public function testRowsFollowTheColumnsNamedBefore(): void
    {
        $insert = Insert::create()->into('users')->columns('email', 'id')->values('a@x', 1)
            ->rows((static function (): iterable {
                yield ['id' => 2, 'email' => 'b@x'];

                yield ['email' => 'c@x', 'id' => 3];
            })())
        ;

        $this->assertSame('INSERT INTO `users` (`email`, `id`) VALUES (\'a@x\', 1), (\'b@x\', 2), (\'c@x\', 3)', (string) $insert);
    }

    public function testRowsBindEachValueAndKeepAnExpression(): void
    {
        $prepared = Insert::create()->into('users')->rows([['id' => 1, 'created_at' => Expression::raw('NOW()')]])->prepare(new PostgresDialect());

        $this->assertSame('INSERT INTO "users" ("id", "created_at") VALUES (?, NOW())', $prepared->sql);
        $this->assertSame([1], $prepared->parameters);
    }

    public function testNoRecordAddsNoRow(): void
    {
        $insert = Insert::create()->into('users')->rows([]);

        $this->assertSame([], $insert->columns);
        $this->assertSame([], $insert->rows);
    }

    /**
     * A refused record leaves the statement as it was, the records before it included.
     *
     * @param callable(): Insert     $build
     * @param iterable<array<mixed>> $records
     */
    #[DataProvider('recordsRefused')]
    public function testARecordTheStatementCannotTakeIsRefused(callable $build, iterable $records, string $message): void
    {
        $insert = $build();
        $before = [$insert->columns, $insert->rows];

        try {
            // @phpstan-ignore argument.type (a record keyed by position is one of the cases refused)
            $insert->rows($records);
            $this->fail('The records were taken.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }

        $this->assertSame($before, [$insert->columns, $insert->rows]);
    }

    /**
     * @return iterable<string, array{callable(): Insert, iterable<array<mixed>>, string}>
     */
    public static function recordsRefused(): iterable
    {
        $blank = static fn (): Insert => Insert::create()->into('t');

        yield 'an empty record' => [$blank, [[]], "rows() takes each record as a map of column to value, and one is empty: defaultValues() inserts a row of every column's default."];

        yield 'a key that is a position' => [$blank, [['a' => 1, 0 => 2]], "rows() takes each record as a map of column to value, and key 0 is not a column's name."];

        yield 'a column missing' => [$blank, [['a' => 1, 'b' => 2], ['b' => 3]], 'A record holds b, and the statement inserts a, b: rows() takes every record with exactly those columns, in any order.'];

        yield 'a column more' => [
            static fn (): Insert => Insert::create()->into('t')->columns('b', 'a'),
            [['a' => 1, 'b' => 2, 'c' => 3]],
            'A record holds a, b, c, and the statement inserts b, a: rows() takes every record with exactly those columns, in any order.',
        ];

        yield 'a column for another' => [$blank, [['a' => 1, 'b' => 2], ['a' => 3, 'c' => 4]], 'A record holds a, c, and the statement inserts a, b: rows() takes every record with exactly those columns, in any order.'];

        yield 'rows by position with no column list' => [
            static fn (): Insert => Insert::create()->into('t')->values(1, 2),
            [['a' => 1, 'b' => 2]],
            'rows() takes the columns from the keys, and the statement already has rows given by position with no column list: name the columns with columns() first.',
        ];

        yield 'a SELECT source' => [static fn (): Insert => Insert::create()->into('t')->select(Select::create()->from('s')), [['a' => 1]], 'INSERT cannot mix VALUES and SELECT.'];

        yield 'DEFAULT VALUES' => [static fn (): Insert => Insert::create()->into('t')->defaultValues(), [['a' => 1]], 'INSERT DEFAULT VALUES takes no columns, VALUES or SELECT.'];
    }

    /** Each chunk is a copy with its share of the rows, in order, and every other clause (#82). */
    public function testAChunkIsACopyWithItsShareOfTheRows(): void
    {
        $insert = Insert::create()->into('t')->rows([['a' => 1], ['a' => 2], ['a' => 3], ['a' => 4], ['a' => 5]])->onConflict('a')->doNothing()->returning('a');

        $chunks = $insert->chunk(2);

        $this->assertSame([
            'INSERT INTO `t` (`a`) VALUES (1), (2) ON CONFLICT (`a`) DO NOTHING RETURNING `a`',
            'INSERT INTO `t` (`a`) VALUES (3), (4) ON CONFLICT (`a`) DO NOTHING RETURNING `a`',
            'INSERT INTO `t` (`a`) VALUES (5) ON CONFLICT (`a`) DO NOTHING RETURNING `a`',
        ], array_map(strval(...), $chunks));
        $this->assertSame('INSERT INTO `t` (`a`) VALUES (1), (2), (3), (4), (5) ON CONFLICT (`a`) DO NOTHING RETURNING `a`', (string) $insert);
        $this->assertNotSame($insert, $chunks[0]);
        $this->assertNotSame($chunks[0], $chunks[1]);
    }

    public function testAChunkHoldsAtMostItsRows(): void
    {
        $insert = Insert::create()->into('t')->rows([['a' => 1], ['a' => 2]]);

        $this->assertSame(['INSERT INTO `t` (`a`) VALUES (1)', 'INSERT INTO `t` (`a`) VALUES (2)'], array_map(strval(...), $insert->chunk(1)));
        $this->assertSame(['INSERT INTO `t` (`a`) VALUES (1), (2)'], array_map(strval(...), $insert->chunk(2)));
        $this->assertSame(['INSERT INTO `t` (`a`) VALUES (1), (2)'], array_map(strval(...), $insert->chunk(1000)));
        $this->assertSame([], Insert::create()->into('t')->columns('a')->chunk(10), 'a statement with no row gives none');
    }

    #[DataProvider('chunksRefused')]
    public function testAChunkWithNoRowsToSplitIsRefused(Insert $insert, int $rows, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $insert->chunk($rows);
    }

    /**
     * @return iterable<string, array{Insert, int, string}>
     */
    public static function chunksRefused(): iterable
    {
        $rows = static fn (): Insert => Insert::create()->into('t')->rows([['a' => 1]]);

        yield 'no row in a chunk' => [$rows(), 0, 'A chunk holds 1 row or more.'];

        yield 'a negative chunk' => [$rows(), -1, 'A chunk holds 1 row or more.'];

        yield 'a SELECT source' => [Insert::create()->into('t')->select(Select::create()->from('s')), 10, 'chunk() splits VALUES rows, and the statement inserts the rows of a SELECT.'];

        yield 'DEFAULT VALUES' => [Insert::create()->into('t')->defaultValues(), 10, 'chunk() splits VALUES rows, and the statement inserts DEFAULT VALUES.'];
    }
}
