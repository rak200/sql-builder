<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Reference\Identifier as SimpleIdentifier;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\SimpleIdentifierRenderer;

/**
 * @internal
 */
#[CoversClass(SimpleIdentifier::class)]
#[CoversClass(SimpleIdentifierRenderer::class)]
final class SimpleIdentifierTest extends TestCase
{
    public function testAcceptsUnqualifiedName(): void
    {
        $this->assertSame('`id`', (string) new SimpleIdentifier('id'));
    }

    public function testRejectsQualifiedName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SimpleIdentifier('u.id');
    }

    public function testRejectsNameWithSpecialCharacters(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SimpleIdentifier('id;DROP');
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame('"account_id"', new SimpleIdentifier('account_id')->toSql(new PostgresDialect()));
    }
}
