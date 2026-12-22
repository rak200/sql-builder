<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Ddl;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Ddl\IndexRenderer;
use ReflectionProperty;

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

    public function testIfNotExistsGuardsCreateIndex(): void
    {
        $index = static fn (): Index => Index::create('i')->table('t')->columns(['a']);

        $this->assertSame('CREATE INDEX IF NOT EXISTS `i` ON `t` (`a`)', (string) $index()->ifNotExists());
        $this->assertSame('CREATE UNIQUE INDEX IF NOT EXISTS `i` ON `t` (`a`)', (string) $index()->unique()->ifNotExists());
        $this->assertSame('CREATE INDEX `i` ON `t` (`a`)', (string) $index()->ifNotExists()->ifNotExists(false));
        $this->assertSame('DROP INDEX `i`', (string) Index::drop('i')->ifNotExists());
    }

    public function testNameCanChangeAfterCreation(): void
    {
        $this->assertSame('CREATE INDEX `i2` ON `t` (`a`)', (string) Index::create('i1')->name('i2')->table('t')->columns(['a']));
    }

    public function testToSqlRendersWithTheGivenDialect(): void
    {
        $this->assertSame('CREATE INDEX "i" ON "t" ("a")', Index::create('i')->table('t')->columns(['a'])->toSql(new PostgresDialect()));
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
        $renderer = new class(new DefaultDialect()) extends IndexRenderer {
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
        return [
            'renderCreate' => ['renderCreate', [Index::create('i')->table('t')->columns(['a'])->unique()], 'CREATE UNIQUE INDEX `i` ON `t` (`a`)'],
            'renderName' => ['renderName', [Index::create('rep.i')->table('rep.t')], '`rep.i`'],
            'renderTable' => ['renderTable', [Index::create('i')->table('rep.t')], '`rep`.`t`'],
        ];
    }

    /** An index's name is one identifier, a dot in it included: the schema is its table's (#128). */
    public function testANameIsOneIdentifier(): void
    {
        $this->assertSame('CREATE INDEX `rep.i` ON `rep`.`t` (`a`)', (string) Index::create('rep.i')->table('rep.t')->columns(['a']));
        $this->assertSame('DROP INDEX `rep.i`', (string) Index::drop('rep.i')->table('rep.t'));
    }

    public function testAnUnknownModeIsRefused(): void
    {
        // The mode is set only by the builder's own static constructors, so an unknown one is
        // forced in through reflection: the renderer must still refuse it by name.
        $component = Index::create('i');
        new ReflectionProperty($component, 'mode')->setValue($component, 'BOGUS');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported index mode: BOGUS');

        (string) $component;
    }
}
