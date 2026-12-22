<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\CheckOption;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\ViewRenderer;
use Rak200\SqlBuilder\Dml\Select;
use ReflectionProperty;

/**
 * @internal
 */
#[CoversClass(View::class)]
#[CoversClass(ViewRenderer::class)]
final class ViewTest extends TestCase
{
    public function testRequiresQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) View::create('v');
    }

    public function testOrReplaceAndIfNotExistsAreMutuallyExclusive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (string) View::create('v')->orReplace()->ifNotExists()->query($this->someSelect());
    }

    public function testMinimalCreateViewIncludesSelectBody(): void
    {
        $select = $this->someSelect();
        $sql = (string) View::create('active_users')->query($select);

        $this->assertStringStartsWith('CREATE VIEW', $sql);
        $this->assertStringContainsString('active_users', $sql);
        $this->assertStringContainsString('AS ' . $select, $sql);
    }

    public function testOrReplaceEmitsKeyword(): void
    {
        $sql = (string) View::create('v')->orReplace()->query($this->someSelect());

        $this->assertStringContainsString('CREATE OR REPLACE', $sql);
    }

    public function testTemporaryEmitsKeyword(): void
    {
        $sql = (string) View::create('v')->temporary()->query($this->someSelect());

        $this->assertStringContainsString('TEMPORARY VIEW', $sql);
    }

    public function testIfNotExistsEmitsKeyword(): void
    {
        $sql = (string) View::create('v')->ifNotExists()->query($this->someSelect());

        $this->assertStringContainsString('IF NOT EXISTS', $sql);
    }

    public function testExplicitColumnList(): void
    {
        $sql = (string) View::create('v')->columns('id', 'name')->query($this->someSelect());

        $this->assertStringContainsString('(`id`, `name`)', $sql);
    }

    public function testWithCheckOptionDefault(): void
    {
        $sql = (string) View::create('v')->query($this->someSelect())->withCheckOption();

        $this->assertStringEndsWith('WITH CHECK OPTION', $sql);
    }

    public function testWithCheckOptionCascaded(): void
    {
        $sql = (string) View::create('v')->query($this->someSelect())->withCheckOption(CheckOption::CASCADED);

        $this->assertStringEndsWith('WITH CASCADED CHECK OPTION', $sql);
    }

    public function testWithCheckOptionLocal(): void
    {
        $sql = (string) View::create('v')->query($this->someSelect())->withCheckOption(CheckOption::LOCAL);

        $this->assertStringEndsWith('WITH LOCAL CHECK OPTION', $sql);
    }

    public function testNameCanChangeAfterCreation(): void
    {
        $this->assertSame(
            'CREATE VIEW `v2` AS SELECT `id` FROM `users`',
            (string) View::create('v1')->name('v2')->query(Select::create()->select('id')->from('users'))
        );
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame(
            'CREATE VIEW "v" AS SELECT "id" FROM "users"',
            View::create('v')->query(Select::create()->select('id')->from('users'))->toSql(new PostgresDialect())
        );
    }

    /**
     * Each protected step of the renderer is reachable from a subclass and renders its own fragment.
     *
     * A dialect extends a renderer by overriding these, so they stay protected; the fragment each
     * one returns is what an override replaces.
     *
     * @param list<mixed> $arguments
     */
    #[DataProvider('fragmentProvider')]
    public function testEachProtectedStepRendersItsFragment(string $method, array $arguments, string $fragment): void
    {
        $renderer = new class(new DefaultDialect()) extends ViewRenderer {
            public function call(string $method, mixed ...$arguments): mixed
            {
                return $this->{$method}(...$arguments);
            }
        };

        $this->assertSame($fragment, $renderer->call($method, ...$arguments));
    }

    /** @return array<string, array{string, list<mixed>, string}> */
    public static function fragmentProvider(): array
    {
        $view = View::create('v')
            ->columns('a')
            ->query(Select::create()->select('a')->from('t'))
            ->withCheckOption(CheckOption::LOCAL)
        ;

        return [
            'renderCreate' => ['renderCreate', [$view], 'CREATE VIEW `v` (`a`) AS SELECT `a` FROM `t` WITH LOCAL CHECK OPTION'],
            'renderDrop' => ['renderDrop', [View::drop('v')->ifExists()], 'DROP VIEW IF EXISTS `v`'],
            'renderColumnList' => ['renderColumnList', [$view], ' (`a`)'],
            'renderCheckOption' => ['renderCheckOption', [$view], ' WITH LOCAL CHECK OPTION'],
        ];
    }

    public function testCascadeClearsAnEarlierRestrict(): void
    {
        $component = View::drop('v')->restrict()->cascade();

        $this->assertSame('DROP VIEW `v` CASCADE', (string) $component);
        $this->assertFalse($component->restrict);
    }

    public function testAnUnknownModeIsRefused(): void
    {
        // The mode is set only by the builder's own static constructors, so an unknown one is
        // forced in through reflection: the renderer must still refuse it by name.
        $component = View::create('v');
        new ReflectionProperty($component, 'mode')->setValue($component, 'BOGUS');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported view mode: BOGUS');

        (string) $component;
    }

    public function testACreateReversesToADrop(): void
    {
        $view = View::create('v')->temporary()->columns('id')->query($this->someSelect());

        $this->assertSame('DROP VIEW "v"', $view->reverse()->toSql(new PostgresDialect()));
        $this->assertSame('DROP VIEW IF EXISTS "v"', View::create('v')->ifNotExists()->query($this->someSelect())->reverse()->toSql(new PostgresDialect()));
        $this->assertSame(View::MODE_CREATE, $view->mode);
    }

    public function testCreateOrReplaceCannotBeReversed(): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('CREATE OR REPLACE VIEW may replace a view v it holds no definition of, so it cannot be reversed.');

        View::create('v')->orReplace()->query($this->someSelect())->reverse();
    }

    public function testADropCannotBeReversed(): void
    {
        $this->expectException(IrreversibleException::class);
        $this->expectExceptionMessage('DROP VIEW holds no definition of v, so it cannot be reversed.');

        View::drop('v')->reverse();
    }

    private function someSelect(): Select
    {
        return Select::create()->select('id')->from('users');
    }
}
