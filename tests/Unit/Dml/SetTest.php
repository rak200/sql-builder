<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dml;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction as SortDirection;
use Rak200\SqlBuilder\Dialect\Renderer\Dml\SetRenderer;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;

/**
 * @internal
 */
#[CoversClass(Set::class)]
#[CoversClass(SetRenderer::class)]
final class SetTest extends TestCase
{
    public function testCreateWrapsSingleQueryInParentheses(): void
    {
        $a = $this->selectFrom('a');
        $set = Set::create($a);

        $this->assertSame("({$a})", (string) $set);
    }

    public function testUnion(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $this->assertSame("({$a}) UNION ({$b})", (string) Set::create($a)->union($b));
    }

    public function testUnionAll(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $this->assertSame("({$a}) UNION ALL ({$b})", (string) Set::create($a)->union($b, all: true));
    }

    public function testExcept(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $this->assertSame("({$a}) EXCEPT ({$b})", (string) Set::create($a)->except($b));
    }

    public function testIntersect(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $this->assertSame("({$a}) INTERSECT ({$b})", (string) Set::create($a)->intersect($b));
    }

    public function testChainedOperators(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');
        $c = $this->selectFrom('c');
        $d = $this->selectFrom('d');

        $sql = (string) Set::create($a)->union($b)->except($c)->intersect($d);

        $this->assertSame("({$a}) UNION ({$b}) EXCEPT ({$c}) INTERSECT ({$d})", $sql);
    }

    public function testOrderByLimitOffsetApplyToCombinedResult(): void
    {
        $a = $this->selectFrom('a');
        $b = $this->selectFrom('b');

        $sql = (string) Set::create($a)
            ->union($b)
            ->orderBy('id', SortDirection::DESC)
            ->limit(10)
            ->offset(5)
        ;

        $this->assertSame("({$a}) UNION ({$b}) ORDER BY `id` DESC LIMIT 10 OFFSET 5", $sql);
    }

    public function testLimitRejectsNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Set::create($this->selectFrom('a'))->limit(-1);
    }

    public function testOffsetRejectsNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Set::create($this->selectFrom('a'))->offset(-1);
    }

    private function selectFrom(string $table): Select
    {
        return Select::create()->select('id')->from($table);
    }
}
