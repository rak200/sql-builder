<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Prepared;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * @internal
 */
#[CoversClass(PreparedStatement::class)]
final class PreparedStatementTest extends TestCase
{
    public function testExposesSqlParametersAndPositions(): void
    {
        $stmt = new PreparedStatement('SELECT * FROM `t` WHERE `id` = ?', [42], ['id' => [0]]);

        $this->assertSame('SELECT * FROM `t` WHERE `id` = ?', $stmt->sql);
        $this->assertSame([42], $stmt->parameters);
        $this->assertSame(['id' => [0]], $stmt->positions);
    }

    public function testParametersAndPositionsDefaultToEmpty(): void
    {
        $stmt = new PreparedStatement('SELECT 1');

        $this->assertSame([], $stmt->parameters);
        $this->assertSame([], $stmt->positions);
    }

    public function testBindChangesEveryPlaceholderOfTheKeyAndNoOther(): void
    {
        $stmt = new PreparedStatement('… ? … ? … ?', [7, 'x', 7], ['uid' => [0, 2], 'tag' => [1]]);

        $this->assertSame($stmt, $stmt->bind('uid', 42));
        $this->assertSame([42, 'x', 42], $stmt->parameters);
    }

    public function testBindTakesAnIntegerKey(): void
    {
        $stmt = new PreparedStatement('… ? … ?', [1, 1], [0 => [0, 1]]);

        $this->assertSame([5, 5], $stmt->bind(0, 5)->parameters);
    }

    public function testBindRefusesAKeyNoPlaceholderCarries(): void
    {
        $stmt = new PreparedStatement('… ?', [1], ['uid' => [0]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("No placeholder carries the key 'nope'.");

        $stmt->bind('nope', 2);
    }
}
