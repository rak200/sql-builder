<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;

/**
 * @internal
 */
#[CoversClass(UnsupportedFeatureException::class)]
final class UnsupportedFeatureExceptionTest extends TestCase
{
    public function testTheRefusalNamesTheVersionThatBringsTheFeatureAndTheDialectsOwn(): void
    {
        $this->assertSame(
            'MariaDB supports RETURNING on UPDATE from 13.0, and this dialect renders for 12.3.',
            UnsupportedFeatureException::forVersion(new MariaDbDialect('12.3'), Feature::UpdateReturning, 'MariaDB', 'RETURNING on UPDATE')->getMessage()
        );
    }

    public function testADialectWithoutAVersionIsToldWhereToGetOne(): void
    {
        $this->assertSame(
            "MariaDB supports RETURNING on UPDATE from 13.0, and this dialect has no version; give it the server's, or build it with Dialect::fromPdo().",
            UnsupportedFeatureException::forVersion(new MariaDbDialect(), Feature::UpdateReturning, 'MariaDB', 'RETURNING on UPDATE')->getMessage()
        );
    }

    public function testAFeatureNoVersionBringsIsRefusedWithoutOne(): void
    {
        $dialect = new class('13.1') extends DefaultDialect {
            public function supportedSince(Feature $feature): bool|string
            {
                return false;
            }
        };

        $this->assertSame(
            'MariaDB does not support RETURNING on UPDATE.',
            UnsupportedFeatureException::forVersion($dialect, Feature::UpdateReturning, 'MariaDB', 'RETURNING on UPDATE')->getMessage()
        );
    }
}
