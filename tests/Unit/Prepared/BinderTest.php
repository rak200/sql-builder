<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Prepared;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Prepared\Binder;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * @internal
 */
#[CoversClass(Binder::class)]
#[CoversClass(PreparedStatement::class)]
final class BinderTest extends TestCase
{
    public function testAnonymousBindsAreFreshPlaceholders(): void
    {
        $binder = new Binder();

        $this->assertSame('?', $binder->bind('a'));
        $this->assertSame('?', $binder->bind('b'));
        $this->assertSame(['a', 'b'], $binder->values());
        $this->assertSame([], $binder->positions());
    }

    public function testAnIntegerKeyRecordsEachPosition(): void
    {
        $binder = new Binder();

        $this->assertSame('?', $binder->bind(10, 1));
        $this->assertSame('?', $binder->bind(20, 2));
        $this->assertSame('?', $binder->bind(10, 1));

        $this->assertSame([10, 20, 10], $binder->values());
        $this->assertSame([1 => [0, 2], 2 => [1]], $binder->positions());
    }

    public function testANamedKeyIsAPositionalPlaceholderAtEveryAppearance(): void
    {
        $binder = new Binder();

        $this->assertSame('?', $binder->bind(100, 'price'));
        $this->assertSame('?', $binder->bind(5, 'qtd'));
        $this->assertSame('?', $binder->bind(100, 'price'));

        $this->assertSame([100, 5, 100], $binder->values());
        $this->assertSame(['price' => [0, 2], 'qtd' => [1]], $binder->positions());
    }

    public function testALaterAppearanceRepeatsTheKeysFirstValue(): void
    {
        $binder = new Binder();

        $binder->bind(7, 'uid');
        $binder->bind('anonymous');
        $binder->bind(null, 'uid');
        $binder->bind(999, 'uid');

        $this->assertSame([7, 'anonymous', 7, 7], $binder->values());
        $this->assertSame(['uid' => [0, 2, 3]], $binder->positions());
    }

    /** Without marking, a placeholder is `?` and a literal question mark `??`, as PDO reads them (#84). */
    public function testABinderThatIsNotMarkingWritesWhatPdoReads(): void
    {
        $binder = new Binder();

        $this->assertSame('?', $binder->bind(1));
        $this->assertSame('??', $binder->questionMark());
    }

    /** A mark carries sixteen random hex digits, so that no text a statement holds passes for one. */
    public function testAMarkingBinderWritesAMarkForEachPlaceholder(): void
    {
        $binder = new Binder()->marking();

        $first = $binder->bind('a');
        $second = $binder->bind('b');

        $this->assertMatchesRegularExpression('/^\x01([0-9a-f]{16})P0\x02$/', $first);
        $this->assertMatchesRegularExpression('/^\x01([0-9a-f]{16})P1\x02$/', $second);
        $this->assertMatchesRegularExpression('/^\x01([0-9a-f]{16})Q\x02$/', $binder->questionMark());
        $this->assertSame(substr($first, 0, 17), substr($second, 0, 17), 'one binder, one random part');
        $this->assertNotSame(substr($first, 0, 17), substr(new Binder()->marking()->bind('a'), 0, 17));
    }

    public function testPreparedTurnsTheMarksBackAndKnowsWhereEachSits(): void
    {
        $binder = new Binder()->marking();
        $sql = 'SELECT ' . $binder->bind("it's") . ', tags ' . $binder->questionMark() . ' ' . $binder->bind(2, 'n') . ', ' . $binder->bind(9, 'n');

        $statement = $binder->prepared($sql, new DefaultDialect());

        $this->assertSame('SELECT ?, tags ?? ?, ?', $statement->sql);
        $this->assertSame(["it's", 2, 2], $statement->parameters);
        $this->assertSame(['n' => [1, 2]], $statement->positions);
        $this->assertSame("SELECT 'it''s', tags ? 2, 2", $statement->toDebugSql());
    }

    /** Text that looks like a mark but carries another random part stays as it is. */
    public function testAnotherBindersMarkIsText(): void
    {
        $other = new Binder()->marking()->bind(1);
        $binder = new Binder()->marking();

        $statement = $binder->prepared("SELECT '{$other}', " . $binder->bind(5));

        $this->assertSame("SELECT '{$other}', ?", $statement->sql);
        $this->assertSame("SELECT '{$other}', 5", $statement->toDebugSql());
    }

    /** @param callable(Binder): string $render */
    #[DataProvider('marksOutOfPlace')]
    public function testAPlaceholderOutOfPlaceIsRefused(callable $render, string $message): void
    {
        $binder = new Binder()->marking();
        $sql = $render($binder);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);

        $binder->prepared($sql);
    }

    /**
     * @return iterable<string, array{callable(Binder): string, string}>
     */
    public static function marksOutOfPlace(): iterable
    {
        yield 'moved' => [
            static fn (Binder $binder): string => implode(' ', array_reverse([$binder->bind(1), $binder->bind(2)])),
            'The SQL holds placeholder 1 where placeholder 0 belongs: a renderer moved, copied or dropped a piece holding one, and the values would bind to the wrong placeholders.',
        ];

        yield 'copied' => [
            static fn (Binder $binder): string => (static fn (string $a, string $b): string => "{$a} {$a} {$b}")($binder->bind(1), $binder->bind(2)),
            'The SQL holds placeholder 0 where placeholder 1 belongs: a renderer moved, copied or dropped a piece holding one, and the values would bind to the wrong placeholders.',
        ];

        yield 'dropped' => [
            static fn (Binder $binder): string => $binder->bind(1) . ($binder->bind(2) === '' ? '?' : ''),
            'The SQL holds 1 of the 2 placeholders bound: a renderer dropped a piece holding one, and the values would bind to the wrong placeholders.',
        ];
    }

    /** SQL with no placeholder mark makes a statement that does not know where its placeholders sit. */
    public function testSqlWithNoMarkMakesAStatementThatCannotWriteItsValues(): void
    {
        $plain = new Binder();
        $own = new class extends Binder {
            public function bind(mixed $value, int|string|null $key = null): string
            {
                parent::bind($value, $key);

                return '?';
            }
        };
        $own->marking();

        foreach ([$plain, $own] as $binder) {
            $statement = $binder->prepared('SELECT ' . $binder->bind(1));

            $this->assertSame('SELECT ?', $statement->sql);
            $this->assertSame([1], $statement->parameters);

            try {
                $statement->toDebugSql();
                $this->fail('The statement wrote its values.');
            } catch (LogicException $exception) {
                $this->assertStringStartsWith('The statement knows where 0 of its 1 placeholders sit', $exception->getMessage());
            }
        }
    }
}
