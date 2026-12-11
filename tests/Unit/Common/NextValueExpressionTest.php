<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\NextValue;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDb105Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Postgres15Dialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Postgres\Renderer\NextValueExpressionRenderer as PostgresNextValueExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\NextValueExpressionRenderer;
use Rak200\SqlBuilder\Dml\Select;

/**
 * A sequence's next value, which each dialect spells its own way.
 *
 * Each spelling was executed when it was written (#51): MariaDB 11.8 and 13.1 take
 * `NEXT VALUE FOR name` in a query and as a column DEFAULT, and PostgreSQL 17 rejects it and takes
 * `nextval('"name"')`, a schema-qualified name included.
 *
 * @internal
 */
#[CoversClass(NextValue::class)]
#[CoversClass(NextValueExpressionRenderer::class)]
#[CoversClass(PostgresNextValueExpressionRenderer::class)]
#[CoversClass(Sequence::class)]
final class NextValueExpressionTest extends TestCase
{
    public function testNextValIsTheSequencesNextValue(): void
    {
        $next = Sequence::create('order_id_seq')->nextVal();

        $this->assertInstanceOf(NextValue::class, $next);
        $this->assertSame('order_id_seq', $next->sequence);
    }

    /** @param Closure(): Dialect $dialect */
    #[DataProvider('spellingProvider')]
    public function testEachDialectSpellsTheNextValue(Closure $dialect, string $plain, string $qualified): void
    {
        $this->assertSame($plain, Sequence::create('s')->nextVal()->toSql($dialect()));
        $this->assertSame($qualified, Sequence::create('app.s')->nextVal()->toSql($dialect()));
    }

    /** @return array<string, array{Closure(): Dialect, string, string}> */
    public static function spellingProvider(): array
    {
        return [
            'default' => [static fn (): Dialect => new DefaultDialect(), 'NEXT VALUE FOR `s`', 'NEXT VALUE FOR `app`.`s`'],
            'MariaDB, its schema flattened as CREATE SEQUENCE flattens it' => [static fn (): Dialect => new MariaDbDialect(), 'NEXT VALUE FOR `s`', 'NEXT VALUE FOR `app_s`'],
            'MariaDB 10.5' => [static fn (): Dialect => new MariaDb105Dialect(), 'NEXT VALUE FOR `s`', 'NEXT VALUE FOR `app_s`'],
            'PostgreSQL' => [static fn (): Dialect => new PostgresDialect(), "nextval('\"s\"')", "nextval('\"app\".\"s\"')"],
            'PostgreSQL 15' => [static fn (): Dialect => new Postgres15Dialect(), "nextval('\"s\"')", "nextval('\"app\".\"s\"')"],
        ];
    }

    public function testPostgresQuotesTheNameAsAnIdentifierThenAsAString(): void
    {
        $this->assertSame("nextval('\"a''b\"')", Sequence::create("a'b")->nextVal()->toSql(new PostgresDialect()));
    }

    public function testTheNameIsNeverAPlaceholder(): void
    {
        $prepared = Select::create()->select(Sequence::create('s')->nextVal())->prepare(new PostgresDialect());

        $this->assertSame("SELECT nextval('\"s\"')", $prepared->sql);
        $this->assertSame([], $prepared->parameters);
    }

    public function testAnAliasRendersOnlyWhereProjected(): void
    {
        $next = static fn (): NextValue => Sequence::create('s')->nextVal()->as('next');

        $this->assertSame('SELECT NEXT VALUE FOR `s` AS `next`', Select::create()->select($next())->toSql(new DefaultDialect()));
        $this->assertSame('SELECT COALESCE(NEXT VALUE FOR `s`, 0)', Select::create()->select(Expression::func('COALESCE', $next(), 0))->toSql(new DefaultDialect()));
        $this->assertSame("SELECT nextval('\"s\"') AS \"next\"", Select::create()->select($next())->toSql(new PostgresDialect()));
    }

    public function testAColumnTakesTheNextValueAsItsDefault(): void
    {
        $column = static fn (): Column => Column::create('id', DataType::Int)->sequence(Sequence::create('s'));

        $this->assertSame('`id` INT NULL DEFAULT NEXT VALUE FOR `s`', $column()->toSql(new MariaDbDialect()));
        $this->assertSame("\"id\" INT NULL DEFAULT nextval('\"s\"')", $column()->toSql(new PostgresDialect()));
    }
}
