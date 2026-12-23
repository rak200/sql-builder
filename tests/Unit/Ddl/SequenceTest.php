<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\SequenceRenderer;
use ReflectionProperty;

/**
 * @internal
 */
#[CoversClass(Sequence::class)]
#[CoversClass(SequenceRenderer::class)]
final class SequenceTest extends TestCase
{
    public function testCreateMinimal(): void
    {
        $sql = (string) Sequence::create('s');

        $this->assertStringStartsWith('CREATE SEQUENCE', $sql);
        $this->assertStringContainsString('s', $sql);
    }

    public function testCreateWithIfNotExists(): void
    {
        $sql = (string) Sequence::create('s')->ifNotExists();

        $this->assertStringContainsString('IF NOT EXISTS', $sql);
    }

    public function testCreateWithOptions(): void
    {
        $sql = (string) Sequence::create('s')
            ->startWith(100)
            ->incrementBy(2)
            ->minValue(10)
            ->maxValue(1000)
            ->cache(20)
            ->cycle()
        ;

        $this->assertStringContainsString('START WITH 100', $sql);
        $this->assertStringContainsString('INCREMENT BY 2', $sql);
        $this->assertStringContainsString('MINVALUE 10', $sql);
        $this->assertStringContainsString('MAXVALUE 1000', $sql);
        $this->assertStringContainsString('CACHE 20', $sql);
        $this->assertStringContainsString('CYCLE', $sql);
    }

    public function testNoMinNoMaxNoCacheNoCycle(): void
    {
        $sql = (string) Sequence::create('s')->noMinValue()->noMaxValue()->noCache()->noCycle();

        $this->assertStringContainsString('NO MINVALUE', $sql);
        $this->assertStringContainsString('NO MAXVALUE', $sql);
        $this->assertStringContainsString('NO CACHE', $sql);
        $this->assertStringContainsString('NO CYCLE', $sql);
    }

    public function testIncrementZeroThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Sequence::create('s')->incrementBy(0);
    }

    public function testCacheMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Sequence::create('s')->cache(0);
    }

    public function testAlterRequiresOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) Sequence::alter('s');
    }

    public function testAlterWithRestartWithValue(): void
    {
        $sql = (string) Sequence::alter('s')->restart(500);

        $this->assertStringStartsWith('ALTER SEQUENCE', $sql);
        $this->assertStringContainsString('RESTART WITH 500', $sql);
    }

    public function testAlterWithDefaultRestart(): void
    {
        $sql = (string) Sequence::alter('s')->restart();

        $this->assertStringEndsWith('RESTART', $sql);
    }

    public function testRestartRequiresAlterMode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Sequence::create('s')->restart(1);
    }

    public function testNameCanChangeAfterCreation(): void
    {
        $this->assertSame('CREATE SEQUENCE `s2`', (string) Sequence::create('s1')->name('s2'));
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame('CREATE SEQUENCE "s"', Sequence::create('s')->toSql(new PostgresDialect()));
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
        $renderer = new class(new DefaultDialect()) extends SequenceRenderer {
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
        return [
            'renderCreate' => ['renderCreate', [Sequence::create('s')->startWith(5)], 'CREATE SEQUENCE `s` START WITH 5'],
            'renderAlter' => ['renderAlter', [Sequence::alter('s')->incrementBy(2)->restart(9)], 'ALTER SEQUENCE `s` INCREMENT BY 2 RESTART WITH 9'],
            'renderDrop' => ['renderDrop', [Sequence::drop('s')->ifExists()->cascade()], 'DROP SEQUENCE IF EXISTS `s` CASCADE'],
            'renderOptions' => ['renderOptions', [Sequence::create('s')->startWith(5)->incrementBy(2)->cache(10)], ' START WITH 5 INCREMENT BY 2 CACHE 10'],
            'renderRestart' => ['renderRestart', [Sequence::alter('s')->restart(9)], ' RESTART WITH 9'],
            'renderNoCache' => ['renderNoCache', [], 'NO CACHE'],
            'renderNoCycle' => ['renderNoCycle', [], 'NO CYCLE'],
        ];
    }

    public function testMinValueClearsAnEarlierNoMinValue(): void
    {
        $component = Sequence::create('s')->noMinValue()->minValue(1);

        $this->assertSame('CREATE SEQUENCE `s` MINVALUE 1', (string) $component);
        $this->assertFalse($component->noMinValue);
    }

    public function testMaxValueClearsAnEarlierNoMaxValue(): void
    {
        $component = Sequence::create('s')->noMaxValue()->maxValue(9);

        $this->assertSame('CREATE SEQUENCE `s` MAXVALUE 9', (string) $component);
        $this->assertFalse($component->noMaxValue);
    }

    public function testCacheClearsAnEarlierNoCache(): void
    {
        $component = Sequence::create('s')->noCache()->cache(5);

        $this->assertSame('CREATE SEQUENCE `s` CACHE 5', (string) $component);
        $this->assertFalse($component->noCache);
    }

    public function testCycleRendersCycle(): void
    {
        $this->assertSame('CREATE SEQUENCE `s` CYCLE', (string) Sequence::create('s')->cycle());
    }

    public function testACacheOfOneIsAccepted(): void
    {
        $this->assertSame('CREATE SEQUENCE `s` CACHE 1', (string) Sequence::create('s')->cache(1));
    }

    public function testACacheBelowOneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Sequence cache must be at least 1.');

        Sequence::create('s')->cache(0);
    }

    public function testRestartWithAValueClearsAnEarlierBareRestart(): void
    {
        $component = Sequence::alter('s')->restart()->restart(5);

        $this->assertSame('ALTER SEQUENCE `s` RESTART WITH 5', (string) $component);
        $this->assertFalse($component->restartDefault);
    }

    public function testCascadeClearsAnEarlierRestrict(): void
    {
        $component = Sequence::drop('s')->restrict()->cascade();

        $this->assertSame('DROP SEQUENCE `s` CASCADE', (string) $component);
        $this->assertFalse($component->restrict);
    }

    public function testAnUnknownModeIsRefused(): void
    {
        // The mode is set only by the builder's own static constructors, so an unknown one is
        // forced in through reflection: the renderer must still refuse it by name.
        $component = Sequence::create('s');
        new ReflectionProperty($component, 'mode')->setValue($component, 'BOGUS');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported sequence mode: BOGUS');

        (string) $component;
    }

    public function testACreateReversesToADrop(): void
    {
        $sequence = Sequence::create('s')->startWith(5);

        $this->assertSame('DROP SEQUENCE "s"', $sequence->reverse()->toSql(new PostgresDialect()));
        $this->assertSame('DROP SEQUENCE IF EXISTS "s"', Sequence::create('s')->ifNotExists()->reverse()->toSql(new PostgresDialect()));
        $this->assertSame(Sequence::MODE_CREATE, $sequence->mode);
    }

    public function testAnAlterCannotBeReversed(): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('ALTER SEQUENCE holds s as it will be, not as it was, so it cannot be reversed.');

        Sequence::alter('s')->restart(1)->reverse();
    }

    public function testADropCannotBeReversed(): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('DROP SEQUENCE holds no definition of s, so it cannot be reversed.');

        Sequence::drop('s')->reverse();
    }
}
