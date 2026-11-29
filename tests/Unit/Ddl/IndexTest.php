<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer;

/**
 * @internal
 */
#[CoversClass(Index::class)]
#[CoversClass(IndexRenderer::class)]
final class IndexTest extends TestCase
{
    public function testBasicIndex(): void
    {
        $sql = (string) Index::create('idx_users_email')->table('users')->columns(['email']);

        $this->assertSame('CREATE INDEX `idx_users_email` ON `users` (`email`)', $sql);
    }

    public function testUniqueIndex(): void
    {
        $sql = (string) Index::create('idx_users_email')->table('users')->columns(['email'])->unique();

        $this->assertSame('CREATE UNIQUE INDEX `idx_users_email` ON `users` (`email`)', $sql);
    }

    public function testCompositeIndex(): void
    {
        $sql = (string) Index::create('idx_x')->table('t')->columns(['a', 'b']);

        $this->assertStringContainsString('(`a`, `b`)', $sql);
    }

    public function testNameCanChangeAfterCreation(): void
    {
        $this->assertSame('CREATE INDEX `i2` ON `t` (`a`)', (string) Index::create('i1')->name('i2')->table('t')->columns(['a']));
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame('CREATE INDEX "i" ON "t" ("a")', Index::create('i')->table('t')->columns(['a'])->toSql(new PostgresDialect()));
    }
}
