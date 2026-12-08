<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Prepared;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Prepared\Binder;

/**
 * @internal
 */
#[CoversClass(Binder::class)]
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
}
