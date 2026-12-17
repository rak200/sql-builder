<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\UniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * @internal
 */
#[CoversClass(UniqueKeyRenderer::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UniqueKeyRenderer::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\Postgres\Renderer\UniqueKeyRenderer::class)]
#[CoversClass(Postgres15Dialect::class)]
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

    public function testPostgres15AcceptsNullsNotDistinct(): void
    {
        $sql = UniqueKey::create('uq')->columns(['email'])->nullsNotDistinct()
            ->toSql(new Postgres15Dialect())
        ;

        $this->assertSame('CONSTRAINT "uq" UNIQUE NULLS NOT DISTINCT ("email")', $sql);
    }

    public function testPostgres15AcceptsNullsDistinct(): void
    {
        $sql = UniqueKey::create()->columns(['email'])->nullsDistinct()
            ->toSql(new Postgres15Dialect())
        ;

        $this->assertSame('UNIQUE NULLS DISTINCT ("email")', $sql);
    }

    public function testPostgresBaseRejectsNullsNotDistinct(): void
    {
        $uk = UniqueKey::create('uq')->columns(['email'])->nullsNotDistinct();

        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage("PostgreSQL supports NULLS [NOT] DISTINCT on a UNIQUE constraint from 15, and this dialect has no version; give it the server's, or build it with Dialect::fromPdo().");
        $uk->toSql(new PostgresDialect());
    }

    public function testPostgresRendersNullsDistinctFromTheVersionThatBroughtIt(): void
    {
        $this->assertSame('UNIQUE NULLS DISTINCT ("email")', UniqueKey::create()->columns(['email'])->nullsDistinct()->toSql(new PostgresDialect('15')));
    }

    public function testPostgresRefusesNullsDistinctInTheVersionBefore(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('PostgreSQL supports NULLS [NOT] DISTINCT on a UNIQUE constraint from 15, and this dialect renders for 14.25.');

        UniqueKey::create()->columns(['email'])->nullsDistinct()->toSql(new PostgresDialect('14.25'));
    }

    public function testPostgresBaseAcceptsUniqueWithoutModifier(): void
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

    public function testMariaDb105RejectsNullsNotDistinct(): void
    {
        $uk = UniqueKey::create('uq')->columns(['email'])->nullsNotDistinct();

        $this->expectException(UnsupportedFeatureException::class);
        $uk->toSql(new MariaDb105Dialect());
    }

    public function testAUniqueKeyWithoutTheModifierRendersOnMariaDb(): void
    {
        $this->assertSame('CONSTRAINT `uq` UNIQUE (`a`)', UniqueKey::create('uq')->columns(['a'])->toSql(new MariaDbDialect()));
    }
}
