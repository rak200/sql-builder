<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expression\Value as ValueExpression;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\ValueExpressionRenderer;
use Rak200\SqlBuilder\Prepared\Binder;

/**
 * @internal
 */
#[CoversClass(ValueExpression::class)]
#[CoversClass(ValueExpressionRenderer::class)]
final class ValueExpressionTest extends TestCase
{
    #[DataProvider('valueProvider')]
    public function testRendersQuotedValue(mixed $value, string $expected): void
    {
        $this->assertSame($expected, (string) new ValueExpression($value));
    }

    /** @return array<string, array{null|bool|float|int|string, string}> */
    public static function valueProvider(): array
    {
        return [
            'null' => [null, 'NULL'],
            'int' => [10, '10'],
            'float' => [3.14, '3.14'],
            'true' => [true, 'TRUE'],
            'false' => [false, 'FALSE'],
            'string' => ['hi', "'hi'"],
            'escapes' => ["it's", "'it''s'"],
        ];
    }

    public function testAppendsAlias(): void
    {
        $expr = new ValueExpression(1)->as('one');

        $this->assertSame('1 AS `one`', (string) $expr);
    }

    public function testABinderTurnsTheValueIntoAPlaceholder(): void
    {
        $binder = new Binder();

        $this->assertSame('?', new DefaultDialect()->withBinder($binder)->renderValueExpression(new ValueExpression(5)));
        $this->assertSame([5], $binder->values());
    }
}
