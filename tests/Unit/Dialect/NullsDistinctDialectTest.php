<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\UniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * @internal
 */
#[CoversClass(UniqueKeyRenderer::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UniqueKeyRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
final class NullsDistinctDialectTest extends TestCase
{
    public function testDefaultDialectAcceptsNullsDistinct(): void
    {
        $sql = UniqueKey::create('uq')->columns(['email'])->nullsNotDistinct()
            ->toSql(new DefaultDialect())
        ;

        $this->assertSame('CONSTRAINT `uq` UNIQUE NULLS NOT DISTINCT (`email`)', $sql);
    }

    public function testPostgresAcceptsNullsNotDistinct(): void
    {
        $sql = UniqueKey::create('uq')->columns(['email'])->nullsNotDistinct()
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame('CONSTRAINT "uq" UNIQUE NULLS NOT DISTINCT ("email")', $sql);
    }

    public function testPostgresAcceptsNullsDistinct(): void
    {
        $sql = UniqueKey::create()->columns(['email'])->nullsDistinct()
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame('UNIQUE NULLS DISTINCT ("email")', $sql);
    }

    public function testPostgresAcceptsUniqueWithoutModifier(): void
    {
        $sql = UniqueKey::create('uq')->columns(['email'])->toSql(new PostgresDialect());

        $this->assertSame('CONSTRAINT "uq" UNIQUE ("email")', $sql);
    }

    public function testMariaDbRejectsNullsNotDistinct(): void
    {
        $uk = UniqueKey::create('uq')->columns(['email'])->nullsNotDistinct();

        $this->expectException(UnsupportedFeatureException::class);
        $uk->toSql(new MariaDbDialect());
    }

    public function testAUniqueKeyWithoutTheModifierRendersOnMariaDb(): void
    {
        $this->assertSame('CONSTRAINT `uq` UNIQUE (`a`)', UniqueKey::create('uq')->columns(['a'])->toSql(new MariaDbDialect()));
    }
}
