<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Lock\Strength;
use Rak200\SqlBuilder\Common\Enum\Lock\WaitPolicy;
use Rak200\SqlBuilder\Dml\Lock;

/**
 * @internal
 */
#[CoversClass(Lock::class)]
final class LockTest extends TestCase
{
    public function testALockTakesEveryTableAndWaitsUnlessTold(): void
    {
        $lock = new Lock(Strength::Share);

        $this->assertSame(Strength::Share, $lock->strength);
        $this->assertSame([], $lock->tables);
        $this->assertSame(WaitPolicy::Block, $lock->wait);
    }

    public function testTheTablesAreAListInTheOrderGiven(): void
    {
        $this->assertSame(['jobs', 'u'], new Lock(Strength::Update, ['a' => 'jobs', 7 => 'u'])->tables);
    }

    /** A dot of a table's own name is no schema (#174). */
    public function testATableIsNamedWithADotOfItsOwn(): void
    {
        $this->assertSame(['jobs\.old'], new Lock(Strength::Update, ['jobs\.old'])->tables);
    }

    /** PostgreSQL rejects a qualified name after OF; a name the FROM clause gives is never qualified. */
    #[DataProvider('namesRefused')]
    public function testATableThatIsNotANameTheFromClauseGivesIsRefused(string $table): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("A lock names each table as the FROM clause does, by its alias where it has one and without a schema, and \"{$table}\" is not such a name.");

        new Lock(Strength::Update, ['jobs', $table]);
    }

    /** @return iterable<string, array{string}> */
    public static function namesRefused(): iterable
    {
        yield 'empty' => [''];

        yield 'with a schema' => ['public.jobs'];

        yield 'with a schema, and a dot of its own' => ['public.jobs\.old'];
    }

    public function testWaitingKeepsTheRestAndLeavesTheLockAsItWas(): void
    {
        $lock = new Lock(Strength::Share, ['jobs']);
        $skipping = $lock->waiting(WaitPolicy::SkipLocked);

        $this->assertSame(Strength::Share, $skipping->strength);
        $this->assertSame(['jobs'], $skipping->tables);
        $this->assertSame(WaitPolicy::SkipLocked, $skipping->wait);
        $this->assertSame(WaitPolicy::Block, $lock->wait);
    }
}
