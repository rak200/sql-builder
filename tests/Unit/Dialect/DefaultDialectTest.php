<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\GroupingMode;
use Rak200\SqlBuilder\Common\Enum\JoinType;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Enum\Operator\Unary as UnaryOperator;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\Binary as BinaryExpression;
use Rak200\SqlBuilder\Common\Expression\Column as ColumnExpression;
use Rak200\SqlBuilder\Common\Expression\Exists;
use Rak200\SqlBuilder\Common\Expression\Func;
use Rak200\SqlBuilder\Common\Expression\Grouping;
use Rak200\SqlBuilder\Common\Expression\Raw;
use Rak200\SqlBuilder\Common\Expression\Subquery;
use Rak200\SqlBuilder\Common\Expression\Unary as UnaryExpression;
use Rak200\SqlBuilder\Common\Expression\UuidInput;
use Rak200\SqlBuilder\Common\Expression\UuidOutput;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Common\Expression\Window as WindowExpression;
use Rak200\SqlBuilder\Common\Join;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Common\Reference\Identifier;
use Rak200\SqlBuilder\Common\Reference\Table as TableReference;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\PrimaryKey;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dml\Cte;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;
use Rak200\SqlBuilder\Prepared\Binder;
use Stringable;

/**
 * @internal
 */
#[CoversClass(DefaultDialect::class)]
#[CoversClass(Dialect::class)]
final class DefaultDialectTest extends TestCase
{
    public function testQuoteValueQuotesAStringable(): void
    {
        $value = new class implements Stringable {
            public function __toString(): string
            {
                return "it's";
            }
        };

        $this->assertSame("'it''s'", Dialect::default()->quoteValue($value));
    }

    public function testQuoteValueRefusesWhatItCannotQuote(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot quote a value of type array.');

        Dialect::default()->quoteValue(['a']);
    }

    public function testDefaultReturnsSingleton(): void
    {
        $this->assertSame(Dialect::default(), Dialect::default());
        $this->assertInstanceOf(DefaultDialect::class, Dialect::default());
    }

    public function testQuoteIdentifierUsesBackticks(): void
    {
        $this->assertSame('`name`', Dialect::default()->quoteIdentifier('name'));
        $this->assertSame('`users`.`id`', Dialect::default()->quoteIdentifier('users.id'));
        $this->assertSame('*', Dialect::default()->quoteIdentifier('*'));
    }

    public function testQuoteValueEscapesBackslashesAndQuotes(): void
    {
        $dialect = Dialect::default();
        $this->assertSame('NULL', $dialect->quoteValue(null));
        $this->assertSame('42', $dialect->quoteValue(42));
        $this->assertSame('TRUE', $dialect->quoteValue(true));
        $this->assertSame("'it''s'", $dialect->quoteValue("it's"));
        $this->assertSame("'a\\\\b'", $dialect->quoteValue('a\b'));
    }

    public function testToSqlRendersWithDefault(): void
    {
        $sql = Select::create()->select('id')->from('users')->toSql(Dialect::default());
        $this->assertSame('SELECT `id` FROM `users`', $sql);
    }

    public function testToStringMatchesToSqlWithDefault(): void
    {
        $select = Select::create()
            ->select('u.name')
            ->from('users', 'u')
            ->where(Expression::binary('u.id', BinaryOperator::Eq, 1))
        ;

        $this->assertSame((string) $select, $select->toSql(Dialect::default()));
    }

    public function testInsertRendersOnDuplicateKeyUpdateUnderDefault(): void
    {
        $sql = (string) Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(1, 'Alice')
            ->onDuplicateKeyUpdate('name', Expression::raw('VALUES(name)'))
        ;

        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $sql);
        $this->assertStringContainsString('VALUES(name)', $sql);
    }

    #[DataProvider('componentProvider')]
    public function testEveryComponentRendersThroughItsRenderer(Closure $render, string $expected): void
    {
        $this->assertSame($expected, $render(new DefaultDialect()));
    }

    /**
     * One component of every kind the dialect renders, beside the SQL its renderer produces.
     *
     * The parameter expression is not here: it renders only through a binder, which the clone test
     * below attaches.
     *
     * @return array<string, array{Closure(DefaultDialect): string, string}>
     */
    public static function componentProvider(): array
    {
        $select = Select::create()->select('id')->from('users');

        return [
            'select' => [static fn (DefaultDialect $d): string => $d->renderSelect($select), 'SELECT `id` FROM `users`'],
            'insert' => [static fn (DefaultDialect $d): string => $d->renderInsert(Insert::create()->into('users')->columns('id')->values(1)), 'INSERT INTO `users` (`id`) VALUES (1)'],
            'update' => [static fn (DefaultDialect $d): string => $d->renderUpdate(Update::create()->table('users')->set('active', 0)), 'UPDATE `users` SET `active` = 0'],
            'delete' => [static fn (DefaultDialect $d): string => $d->renderDelete(Delete::create()->from('users')), 'DELETE FROM `users`'],
            'set' => [static fn (DefaultDialect $d): string => $d->renderSet(Set::create($select)->union(Select::create()->select('id')->from('admins'))), '(SELECT `id` FROM `users`) UNION (SELECT `id` FROM `admins`)'],
            'cte' => [static fn (DefaultDialect $d): string => $d->renderCte(new Cte('active', $select)), '`active` AS (SELECT `id` FROM `users`)'],
            'merge' => [static fn (DefaultDialect $d): string => $d->renderMerge(Merge::create()->into('users')->using('staging', 's')->on(Expression::raw('TRUE'))->whenMatchedDelete()), 'MERGE INTO `users` USING `staging` AS `s` ON TRUE WHEN MATCHED THEN DELETE'],
            'table' => [static fn (DefaultDialect $d): string => $d->renderTable(Table::create('users')->column(Column::create('id', DataType::Int))), 'CREATE TABLE `users` (`id` INT NULL)'],
            'table with a check, dispatched as an expression' => [static fn (DefaultDialect $d): string => $d->renderTable(Table::create('t')->column(Column::create('id', DataType::Int))->constraint(Check::create('chk')->condition('id > 0'))), 'CREATE TABLE `t` (`id` INT NULL, CONSTRAINT `chk` CHECK (id > 0))'],
            'column' => [static fn (DefaultDialect $d): string => $d->renderColumn(Column::create('id', DataType::Int)), '`id` INT NULL'],
            'view' => [static fn (DefaultDialect $d): string => $d->renderView(View::create('v')->query($select)), 'CREATE VIEW `v` AS SELECT `id` FROM `users`'],
            'sequence' => [static fn (DefaultDialect $d): string => $d->renderSequence(Sequence::create('s')), 'CREATE SEQUENCE `s`'],
            'index' => [static fn (DefaultDialect $d): string => $d->renderIndex(Index::create('idx')->table('users')->columns(['id'])), 'CREATE INDEX `idx` ON `users` (`id`)'],
            'schema' => [static fn (DefaultDialect $d): string => $d->renderSchema(Schema::create('app')), 'CREATE SCHEMA `app`'],
            'primary key' => [static fn (DefaultDialect $d): string => $d->renderPrimaryKey(PrimaryKey::create()->columns(['id'])), 'PRIMARY KEY (`id`)'],
            'unique key' => [static fn (DefaultDialect $d): string => $d->renderUniqueKey(UniqueKey::create('uq')->columns(['email'])), 'CONSTRAINT `uq` UNIQUE (`email`)'],
            'foreign key' => [static fn (DefaultDialect $d): string => $d->renderForeignKey(ForeignKey::create('fk')->columns(['role_id'])->references('roles', ['id'])), 'CONSTRAINT `fk` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)'],
            'check' => [static fn (DefaultDialect $d): string => $d->renderCheck(Check::create('chk')->condition('id > 0')), 'CONSTRAINT `chk` CHECK (id > 0)'],
            'binary expression' => [static fn (DefaultDialect $d): string => $d->renderBinaryExpression(new BinaryExpression(new ColumnReference('a'), BinaryOperator::Eq, new Value(1))), '(`a` = 1)'],
            'unary expression' => [static fn (DefaultDialect $d): string => $d->renderUnaryExpression(new UnaryExpression(UnaryOperator::Not, new ColumnReference('active'))), 'NOT (`active`)'],
            'case expression' => [static fn (DefaultDialect $d): string => $d->renderCaseExpression(Expression::case()->when(Expression::raw('a > 0'), 'pos')->else('neg')), 'CASE WHEN a > 0 THEN \'pos\' ELSE \'neg\' END'],
            'column expression' => [static fn (DefaultDialect $d): string => $d->renderColumnExpression(new ColumnExpression('id', 'user_id')), '`id` AS `user_id`'],
            'column reference' => [static fn (DefaultDialect $d): string => $d->renderColumnReference(new ColumnReference('u.id')), '`u`.`id`'],
            'value expression' => [static fn (DefaultDialect $d): string => $d->renderValueExpression(new Value("it's")), '\'it\'\'s\''],
            'uuid input' => [static fn (DefaultDialect $d): string => $d->renderUuidInputExpression(new UuidInput(new Value('aaaa'))), '\'aaaa\''],
            'uuid output' => [static fn (DefaultDialect $d): string => $d->renderUuidOutputExpression(new UuidOutput(new ColumnExpression('id'))), '`id`'],
            'raw expression' => [static fn (DefaultDialect $d): string => $d->renderRawExpression(new Raw('NOW()')), 'NOW()'],
            'function expression' => [static fn (DefaultDialect $d): string => $d->renderFunctionExpression(new Func('lower', 'email')), 'LOWER(`email`)'],
            'grouping expression' => [static fn (DefaultDialect $d): string => $d->renderGroupingExpression(new Grouping(GroupingMode::Rollup, 'a', 'b')), 'ROLLUP (`a`, `b`)'],
            'exists expression' => [static fn (DefaultDialect $d): string => $d->renderExistsExpression(new Exists(new Subquery($select))), 'EXISTS ((SELECT `id` FROM `users`))'],
            'subquery expression' => [static fn (DefaultDialect $d): string => $d->renderSubqueryExpression(new Subquery($select, 'sq')), '(SELECT `id` FROM `users`) AS `sq`'],
            'simple identifier' => [static fn (DefaultDialect $d): string => $d->renderSimpleIdentifier(new Identifier('account_id')), '`account_id`'],
            'table reference' => [static fn (DefaultDialect $d): string => $d->renderTableReference(new TableReference('users', 'u')), '`users` AS `u`'],
            'order' => [static fn (DefaultDialect $d): string => $d->renderOrder(new Order('name', Direction::DESC)), '`name` DESC'],
            'join' => [static fn (DefaultDialect $d): string => $d->renderJoin(new Join(JoinType::LEFT, 'roles', 'r', Expression::raw('TRUE'))), 'LEFT JOIN `roles` AS `r` ON TRUE'],
            'window' => [static fn (DefaultDialect $d): string => $d->renderWindow(Window::create()->partitionBy('a')->orderBy('b')), '(PARTITION BY `a` ORDER BY `b` ASC)'],
            'window expression' => [static fn (DefaultDialect $d): string => $d->renderWindowExpression(new WindowExpression(new Func('ROW_NUMBER'), Window::create()->orderBy('b'))), 'ROW_NUMBER() OVER (ORDER BY `b` ASC)'],
        ];
    }

    public function testACloneWithABinderRendersThroughRenderersOfItsOwn(): void
    {
        $dialect = new DefaultDialect();
        // The original builds and keeps its renderers first, bound to itself and to no binder.
        $dialect->renderSelect(Select::create()->from('users')->where(Expression::binary('id', BinaryOperator::Eq, 1)));

        $binder = new Binder();
        $sql = $dialect->withBinder($binder)->renderSelect(
            Select::create()->from('users')->where(Expression::binary('id', BinaryOperator::Eq, Expression::param('id', 7)))
        );

        $this->assertSame('SELECT * FROM `users` WHERE (`id` = :id)', $sql);
        $this->assertSame(['id' => 7], $binder->values());
    }
}
