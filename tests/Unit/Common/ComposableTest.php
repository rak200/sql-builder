<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use LogicException;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Composable;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;

/**
 * Building a statement in steps decided at run time: `when()`, `unless()` and `tap()` (#74).
 *
 * @internal
 */
#[CoversTrait(Composable::class)]
final class ComposableTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];

    /** The issue's example: a page built from a shared base, which stays as it was. */
    #[DataProvider('searches')]
    public function testAPageIsBuiltFromABaseWithoutBreakingTheChain(string $term, string $sql): void
    {
        $base = Select::create()->from('users')->orderBy('name');

        $page = (clone $base)
            ->when($term !== '', static fn (Select $q): Select => $q->where(Expression::contains('name', $term)))
            ->resetOrderBy()->orderBy('created_at', Direction::DESC)
            ->limit(20)
        ;

        $this->assertSame($sql, $page->toSql(new DefaultDialect()));
        $this->assertSame('SELECT * FROM `users` ORDER BY `name` ASC', $base->toSql(new DefaultDialect()));
    }

    /**
     * A search term, and the page it gives.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function searches(): iterable
    {
        yield 'a term' => ['ann', "SELECT * FROM `users` WHERE (`name` LIKE '%ann%' ESCAPE '!') ORDER BY `created_at` DESC LIMIT 20"];

        yield 'no term' => ['', 'SELECT * FROM `users` ORDER BY `created_at` DESC LIMIT 20'];
    }

    /**
     * Which step each call runs, given its condition.
     *
     * @param list<string> $ran
     */
    #[DataProvider('steps')]
    public function testEachCallRunsTheStepItsConditionChooses(string $method, bool $condition, bool $otherwise, array $ran): void
    {
        $select = Select::create();
        $then = $this->step('then');
        $else = $otherwise ? $this->step('otherwise') : null;

        $returned = $method === 'when' ? $select->when($condition, $then, $else) : $select->unless($condition, $then, $else);

        $this->assertSame($select, $returned);
        $this->assertSame($ran, $this->ran);
    }

    /**
     * Each call, the condition it is given, whether it has an `$otherwise`, and the steps it runs.
     *
     * @return iterable<string, array{string, bool, bool, list<string>}>
     */
    public static function steps(): iterable
    {
        yield 'when, holding' => ['when', true, false, ['then']];

        yield 'when, not holding' => ['when', false, false, []];

        yield 'when, holding, with otherwise' => ['when', true, true, ['then']];

        yield 'when, not holding, with otherwise' => ['when', false, true, ['otherwise']];

        yield 'unless, holding' => ['unless', true, false, []];

        yield 'unless, not holding' => ['unless', false, false, ['then']];

        yield 'unless, holding, with otherwise' => ['unless', true, true, ['otherwise']];

        yield 'unless, not holding, with otherwise' => ['unless', false, true, ['then']];
    }

    public function testTapRunsItsStepOnTheBuilder(): void
    {
        $select = Select::create()->from('t');
        $onlyActive = static fn (Select $q): Select => $q->where(Expression::eq('active', true));

        $this->assertSame($select, $select->tap($onlyActive));
        $this->assertSame('SELECT * FROM `t` WHERE (`active` = TRUE)', $select->toSql(new DefaultDialect()));
    }

    /** A step that returns nothing builds on the builder all the same. */
    public function testAStepMayReturnNothing(): void
    {
        $select = Select::create()->from('t');

        $select->when(true, static function (Select $q): void {
            $q->limit(1);
        });

        $this->assertSame('SELECT * FROM `t` LIMIT 1', $select->toSql(new DefaultDialect()));
    }

    /** Every builder takes the steps, and hands each one itself. */
    #[DataProvider('builders')]
    public function testEveryBuilderTakesSteps(object $builder): void
    {
        // @phpstan-ignore method.notFound (each builder the provider gives uses the trait)
        $returned = $builder->tap(function (object $given) use ($builder): void {
            $this->assertSame($builder, $given);
            $this->ran[] = 'tap';
        });

        $this->assertSame($builder, $returned);
        $this->assertSame(['tap'], $this->ran);
    }

    /**
     * One of each builder.
     *
     * @return iterable<string, array{object}>
     */
    public static function builders(): iterable
    {
        yield 'Select' => [Select::create()];

        yield 'Insert' => [Insert::create()];

        yield 'Update' => [Update::create()];

        yield 'Delete' => [Delete::create()];

        yield 'Merge' => [Merge::create()];

        yield 'Set' => [Set::create(Select::create()->from('a'))];
    }

    /**
     * A step that returns anything but the builder it was given is refused, and the refusal names
     * the call and what came back.
     */
    #[DataProvider('strays')]
    public function testAStepThatReturnsAnythingElseIsRefused(string $method, callable $step, string $returned): void
    {
        $select = Select::create();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("The step given to {$method}() returned {$returned}, which is not the builder it was given: a step builds on that builder and returns it or nothing, as a copy or a new builder it returned would be lost.");

        match ($method) {
            'when' => $select->when(true, $step),
            'unless' => $select->unless(false, $step),
            default => $select->tap($step),
        };
    }

    /**
     * Each call, a step that returns something else, and how the refusal names it.
     *
     * @return iterable<string, array{string, callable, string}>
     */
    public static function strays(): iterable
    {
        yield 'a copy, from when()' => ['when', static fn (Select $q): Select => (clone $q)->limit(1), Select::class];

        yield 'a new builder, from unless()' => ['unless', static fn (Select $q): Select => Select::create(), Select::class];

        yield 'a number, from tap()' => ['tap', static fn (Select $q): int => 1, 'int'];

        yield 'false, from when()' => ['when', static fn (Select $q): bool => false, 'bool'];
    }

    /** A step that records it ran, under a name. */
    private function step(string $name): callable
    {
        return function (Select $q) use ($name): Select {
            $this->ran[] = $name;

            return $q;
        };
    }
}
