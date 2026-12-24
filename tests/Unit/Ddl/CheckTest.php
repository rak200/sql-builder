<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Constraint;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\CheckRenderer;

/**
 * @internal
 */
#[CoversClass(Check::class)]
#[CoversClass(Constraint::class)]
#[CoversClass(CheckRenderer::class)]
final class CheckTest extends TestCase
{
    public function testUnnamedCheckWithStringCondition(): void
    {
        $this->assertSame('CHECK (age >= 18)', (string) Check::create()->condition('age >= 18'));
    }

    public function testNamedCheckWithStringCondition(): void
    {
        $sql = (string) Check::create('chk_age')->condition('age >= 18');

        $this->assertSame('CONSTRAINT `chk_age` CHECK (age >= 18)', $sql);
    }

    public function testCheckWithExpressionCondition(): void
    {
        $expr = Expression::binary('age', BinaryOperator::Ge, 18);
        $sql = (string) Check::create('chk_age')->condition($expr);

        $this->assertSame('CONSTRAINT `chk_age` CHECK ((`age` >= 18))', $sql);
    }

    public function testEmptyConditionRendersKeywordOnly(): void
    {
        $this->assertSame('CHECK', (string) Check::create());
    }

    public function testNameCanChangeAfterCreation(): void
    {
        $this->assertSame('CONSTRAINT `c2` CHECK (a > 0)', (string) Check::create('c1')->name('c2')->condition('a > 0'));
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame('CONSTRAINT "c1" CHECK (a > 0)', Check::create('c1')->condition('a > 0')->toSql(new PostgresDialect()));
    }

    /** `NOT VALID` is how an ALTER TABLE adds the constraint, which writes it, so the constraint by itself renders the same. */
    public function testNotValidLeavesTheConstraintsOwnSqlAsItIs(): void
    {
        $check = static fn (): Check => Check::create('ck')->condition('a > 0');

        $this->assertSame([false, true, false], [$check()->notValid, $check()->notValid()->notValid, $check()->notValid()->notValid(false)->notValid]);
        $this->assertSame((string) $check(), (string) $check()->notValid());
    }
}
