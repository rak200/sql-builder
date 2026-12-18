<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\MergeRenderer;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\MergeClause;
use Rak200\SqlBuilder\Dml\Select;

/**
 * @internal
 */
#[CoversClass(Merge::class)]
#[CoversClass(MergeClause::class)]
#[CoversClass(MergeRenderer::class)]
final class MergeTest extends TestCase
{
    public function testFullMergeRoundTrip(): void
    {
        $merge = Merge::create()
            ->into('target', 't')
            ->using('source', 's')
            ->on(Expr::binary('t.id', Binary::Eq, Expr::ref('s.id')))
            ->whenMatchedUpdate(['name' => Expr::ref('s.name')])
            ->whenNotMatchedInsert(['id', 'name'], [Expr::ref('s.id'), Expr::ref('s.name')])
        ;

        $sql = (string) $merge;

        $this->assertSame(
            'MERGE INTO `target` AS `t` USING `source` AS `s` '
            . 'ON (`t`.`id` = `s`.`id`) '
            . 'WHEN MATCHED THEN UPDATE SET `name` = `s`.`name` '
            . 'WHEN NOT MATCHED THEN INSERT (`id`, `name`) VALUES (`s`.`id`, `s`.`name`)',
            $sql
        );
    }

    public function testWhenMatchedDelete(): void
    {
        $sql = (string) Merge::create()
            ->into('t')->using('s')
            ->on(Expr::raw('TRUE'))
            ->whenMatchedDelete(Expr::binary('s.flag', Binary::Eq, true))
        ;

        $this->assertStringContainsString('WHEN MATCHED AND (`s`.`flag` = TRUE) THEN DELETE', $sql);
    }

    public function testWhenDoNothing(): void
    {
        $sql = (string) Merge::create()
            ->into('t')->using('s')
            ->on(Expr::raw('TRUE'))
            ->whenDoNothing(matched: false)
        ;

        $this->assertStringContainsString('WHEN NOT MATCHED THEN DO NOTHING', $sql);
    }

    public function testUsingSubquery(): void
    {
        $source = Select::create()->select('id')->from('staging');

        $sql = (string) Merge::create()
            ->into('t')->using($source, 'src')
            ->on(Expr::raw('TRUE'))
            ->whenMatchedDelete()
        ;

        $this->assertStringContainsString('USING (SELECT `id` FROM `staging`) AS `src`', $sql);
    }

    public function testInsertColumnValueMismatchRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Merge::create()->whenNotMatchedInsert(['a', 'b'], [1]);
    }

    public function testMissingTargetRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) Merge::create()->using('s')->on(Expr::raw('TRUE'))->whenMatchedDelete();
    }

    public function testMissingClausesRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) Merge::create()->into('t')->using('s')->on(Expr::raw('TRUE'));
    }

    public function testReturning(): void
    {
        $sql = (string) Merge::create()
            ->into('t')->using('s')
            ->on(Expr::raw('TRUE'))
            ->whenMatchedDelete()
            ->returning('id')
        ;

        $this->assertStringContainsString('RETURNING `id`', $sql);
    }

    public function testReturningKeepsAnExpression(): void
    {
        $sql = (string) Merge::create()->into('t')->using('s')->on(Expr::raw('TRUE'))->whenMatchedDelete()->returning(Expr::raw('1'));

        $this->assertSame('MERGE INTO `t` USING `s` ON TRUE WHEN MATCHED THEN DELETE RETURNING 1', $sql);
    }

    public function testAScalarAssignmentBecomesAValue(): void
    {
        $sql = (string) Merge::create()->into('t')->using('s')->on(Expr::raw('TRUE'))->whenMatchedUpdate(['a' => 5]);

        $this->assertSame('MERGE INTO `t` USING `s` ON TRUE WHEN MATCHED THEN UPDATE SET `a` = 5', $sql);
    }

    public function testAnInsertWithNoColumnsUsesDefaultValues(): void
    {
        $sql = (string) Merge::create()->into('t')->using('s')->on(Expr::raw('TRUE'))->whenNotMatchedInsert([], []);

        $this->assertSame('MERGE INTO `t` USING `s` ON TRUE WHEN NOT MATCHED THEN INSERT DEFAULT VALUES', $sql);
    }

    public function testASourceIsRequired(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MERGE requires a source; call using().');

        (string) Merge::create()->into('t')->on(Expr::raw('TRUE'))->whenMatchedDelete();
    }

    public function testAnOnConditionIsRequired(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MERGE requires an ON condition.');

        (string) Merge::create()->into('t')->using('s')->whenMatchedDelete();
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $sql = Merge::create()->into('t')->using('s')->on(Expr::raw('TRUE'))->whenMatchedDelete()->toSql(new Postgres15Dialect());

        $this->assertSame('MERGE INTO "t" USING "s" ON TRUE WHEN MATCHED THEN DELETE', $sql);
    }

    public function testPrepareBindsTheAssignedValues(): void
    {
        $prepared = Merge::create()->into('t')->using('s')->on(Expr::raw('TRUE'))->whenMatchedUpdate(['a' => 5])->prepare(new DefaultDialect());

        $this->assertSame('MERGE INTO `t` USING `s` ON TRUE WHEN MATCHED THEN UPDATE SET `a` = ?', $prepared->sql);
        $this->assertSame([5], $prepared->parameters);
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
        $renderer = new class(new DefaultDialect()) extends MergeRenderer {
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
        $merge = Merge::create()
            ->into('t')
            ->using('s')
            ->on(Expr::raw('TRUE'))
            ->whenMatchedUpdate(['a' => Expr::ref('s.a')])
            ->whenNotMatchedInsert(['a'], [Expr::ref('s.a')])
            ->returning('a')
        ;

        return [
            'renderClause' => ['renderClause', [$merge->clauses[0]], 'WHEN MATCHED THEN UPDATE SET `a` = `s`.`a`'],
            'renderUpdateAssignments' => ['renderUpdateAssignments', [$merge->clauses[0]], '`a` = `s`.`a`'],
            'renderInsertAction' => ['renderInsertAction', [$merge->clauses[1]], 'INSERT (`a`) VALUES (`s`.`a`)'],
            'renderReturning' => ['renderReturning', [$merge], ' RETURNING `a`'],
        ];
    }

    public function testAnInsertBranchKeepsItsColumnsAndValuesAsLists(): void
    {
        $merge = Merge::create()->into('t')->using('s')->on(Expr::raw('TRUE'))
            ->whenNotMatchedInsert(['k' => 'a', 'l' => 'b'], ['x' => Expr::ref('s.a'), 'y' => 2])
        ;

        $this->assertSame(['a', 'b'], $merge->clauses[0]->insertColumns);
        $this->assertSame([0, 1], array_keys($merge->clauses[0]->insertValues));
        $this->assertInstanceOf(Value::class, $merge->clauses[0]->insertValues[1]);
        $this->assertSame('2', (string) $merge->clauses[0]->insertValues[1]);
    }

    public function testEveryAssignmentOfAnUpdateBranchRenders(): void
    {
        $sql = (string) Merge::create()->into('t')->using('s')->on(Expr::raw('TRUE'))->whenMatchedUpdate(['a' => 1, 'b' => 2]);

        $this->assertSame('MERGE INTO `t` USING `s` ON TRUE WHEN MATCHED THEN UPDATE SET `a` = 1, `b` = 2', $sql);
    }

    public function testInsertValuesAndReturningRenderWithTheGivenDialect(): void
    {
        $sql = Merge::create()->into('t')->using('s')->on(Expr::raw('TRUE'))
            ->whenNotMatchedInsert(['a'], [Expr::ref('s.a')])
            ->returning('a')
            ->toSql(new PostgresDialect('17'))
        ;

        $this->assertSame('MERGE INTO "t" USING "s" ON TRUE WHEN NOT MATCHED THEN INSERT ("a") VALUES ("s"."a") RETURNING "a"', $sql);
    }

    public function testAClauseRefusesInsertListsOfDifferentLengths(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MERGE INSERT: column and value lists must have equal length.');

        new MergeClause('insert', false, insertColumns: ['a', 'b'], insertValues: [Expr::ref('s.a')]);
    }

    public function testAnUnknownClauseKindIsRefusedByName(): void
    {
        $renderer = new class(new DefaultDialect()) extends MergeRenderer {
            public function call(string $method, mixed ...$arguments): mixed
            {
                return $this->{$method}(...$arguments);
            }
        };
        $kind = 'bogus';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown MERGE clause kind: bogus');

        // @phpstan-ignore argument.type (an unknown kind is exactly what the arm refuses)
        $renderer->call('renderClause', new MergeClause($kind, true));
    }

    /** An ON that holds for every row is refused, since it would pair every source row with every target row (#74). */
    public function testAnOnThatHoldsForEveryRowIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The condition holds for every row, as an Expr::and() of no terms does, and as the ON of a MERGE would pair every source row with every target row.');

        Merge::create()->into('t')->using('s')->on(Expr::or(Expr::eq('t.id', Expr::ref('s.id')), Expr::and()));
    }

    /** An ON that holds for no row is taken (#74). */
    public function testAnOnThatHoldsForNoRowIsTaken(): void
    {
        $merge = Merge::create()->into('t')->using('s')->on(Expr::or())->whenMatchedDelete();

        $this->assertStringContainsString(' ON (1 = 0) ', $merge->toSql(new DefaultDialect()));
    }
}
