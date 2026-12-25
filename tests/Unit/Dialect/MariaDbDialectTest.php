<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\BinaryExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\CastExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ColumnRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ConcatExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\DateAddExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\DeleteRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\EnumTypeRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ExcludedExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ForeignKeyRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\FunctionExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\GroupingExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\IndexRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\InsertRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JoinRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonContainsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonLengthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonTextExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\MergeRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\OrderRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\PrivilegeRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\RandomExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\RegexpExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SchemaRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SelectRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SequenceRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\SetRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\StringAggExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\TableRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UniqueKeyRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UpdateRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidOutputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\ViewRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\WindowRenderer;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Update;

/**
 * @internal
 */
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(InsertRenderer::class)]
#[CoversClass(UpdateRenderer::class)]
#[CoversClass(DeleteRenderer::class)]
#[CoversClass(TableRenderer::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\Renderer\Ddl\TableRenderer::class)]
final class MariaDbDialectTest extends TestCase
{
    /** Every table after UPDATE, and each column set qualified, but one already qualified (#80). */
    public function testAnUpdateThatReadsOtherTablesIsAMultiTableUpdate(): void
    {
        $update = Update::create()
            ->table('users', 'u')
            ->set('name', Expression::ref('a.name'))
            ->set('a.seen', true)
            ->from('audit', 'a')
            ->from('logs')
            ->where(Expression::eq('a.user_id', Expression::ref('u.id')))
            ->limit(10)
        ;

        $this->assertSame(
            'UPDATE `users` AS `u`, `audit` AS `a`, `logs` SET `u`.`name` = `a`.`name`, `a`.`seen` = TRUE WHERE (`a`.`user_id` = `u`.`id`) LIMIT 10',
            $update->toSql(new MariaDbDialect())
        );
    }

    /** A dot of a column's own name qualifies nothing, so the target still qualifies the column (#174). */
    public function testAMultiTableUpdateQualifiesAColumnWithADotInItsName(): void
    {
        $update = Update::create()->table('users', 'u')->set('full\.name', 1)->set('u.last\.name', 2)->from('audit');

        $this->assertSame('UPDATE `users` AS `u`, `audit` SET `u`.`full.name` = 1, `u`.`last.name` = 2', $update->toSql(new MariaDbDialect()));
    }

    /** A target without an alias qualifies its columns by its name, flattened like every name. */
    public function testAMultiTableUpdateQualifiesByTheTablesNameWithoutAnAlias(): void
    {
        $update = Update::create()->table('app.users')->set('name', Expression::ref('app.audit.name'))->from('app.audit');

        $this->assertSame('UPDATE `app_users`, `app_audit` SET `app_users`.`name` = `app_audit`.`name`', $update->toSql(new MariaDbDialect()));
    }

    /** The values bind in the order they are written, the tables having none. */
    public function testAMultiTableUpdateBindsItsValuesInOrder(): void
    {
        $prepared = Update::create()->table('users', 'u')->set('score', 99)->from('audit', 'a')
            ->where(Expression::and(Expression::eq('a.user_id', Expression::ref('u.id')), Expression::gt('a.score', 15)))
            ->prepare(new MariaDbDialect())
        ;

        $this->assertSame('UPDATE `users` AS `u`, `audit` AS `a` SET `u`.`score` = ? WHERE ((`a`.`user_id` = `u`.`id`) AND (`a`.`score` > ?))', $prepared->sql);
        $this->assertSame([99, 15], $prepared->parameters);
    }

    /** The DELETE names its table before FROM, by alias or by name (#80). */
    public function testADeleteThatReadsOtherTablesIsAMultiTableDelete(): void
    {
        $delete = Delete::create()->from('users', 'u')->using('audit', 'a')->using('logs')->where(Expression::eq('a.user_id', Expression::ref('u.id')));

        $this->assertSame('DELETE `u` FROM `users` AS `u`, `audit` AS `a`, `logs` WHERE (`a`.`user_id` = `u`.`id`)', $delete->toSql(new MariaDbDialect()));
        $this->assertSame('DELETE `app_users` FROM `app_users`, `audit`', Delete::create()->from('app.users')->using('audit')->toSql(new MariaDbDialect()));
    }

    public function testAMultiTableDeleteTakesOrderByAndLimit(): void
    {
        $delete = Delete::create()->from('users', 'u')->using('audit', 'a')->where(Expression::eq('a.user_id', Expression::ref('u.id')))->orderBy('u.id')->limit(1);

        $this->assertSame(
            'DELETE `u` FROM `users` AS `u`, `audit` AS `a` WHERE (`a`.`user_id` = `u`.`id`) ORDER BY `u`.`id` ASC LIMIT 1',
            $delete->toSql(new MariaDbDialect())
        );
    }

    #[DataProvider('multiTableRefusals')]
    public function testAMultiTableWriteRefusesWhatMariaDbHasNoneOfOrGetsWrong(Delete|Update $statement, string $version, string $message): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage($message);

        $statement->toSql(new MariaDbDialect($version));
    }

    /** @return iterable<string, array{Delete|Update, string, string}> */
    public static function multiTableRefusals(): iterable
    {
        $update = static fn (): Update => Update::create()->table('t')->set('a', Expression::ref('s.a'))->from('s');
        $delete = static fn (): Delete => Delete::create()->from('t')->using('s');

        yield 'ORDER BY on an UPDATE, on the newest MariaDB too' => [
            $update()->orderBy('s.a'),
            '13.1',
            'MariaDB can take the values of a sorted multi-table UPDATE from the wrong rows of the join (MDEV-41585), so ORDER BY is refused beside from(); sort an UPDATE of one table that reads the others in a subquery.',
        ];

        yield 'RETURNING on an UPDATE, where an UPDATE of one table takes it' => [$update()->returning('a'), '13.0', 'MariaDB does not support RETURNING on a multi-table UPDATE.'];

        yield 'RETURNING on a DELETE' => [$delete()->returning('a'), '13.1', 'MariaDB does not support RETURNING on a multi-table DELETE.'];
    }

    #[DataProvider('incompleteMultiTableWrites')]
    public function testAMultiTableWriteIsStillAskedForWhatItLacks(Delete|Update $statement, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $statement->toSql(new MariaDbDialect());
    }

    /** @return iterable<string, array{Delete|Update, string}> */
    public static function incompleteMultiTableWrites(): iterable
    {
        yield 'an UPDATE without a table' => [Update::create()->set('a', 1)->from('s'), 'UPDATE requires a target table; call table().'];

        yield 'an UPDATE that sets nothing' => [Update::create()->table('t')->from('s'), 'UPDATE requires at least one SET assignment.'];

        yield 'a DELETE without a table' => [Delete::create()->using('s'), 'DELETE requires a target table; call from().'];
    }

    public function testInsertOnDuplicateKeyUpdateStillSupported(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(1, 'a')
            ->onDuplicateKeyUpdate('name', Expression::raw('VALUES(name)'))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $sql);
    }

    public function testCreateTableKeepsItsIndexesInsideTheDefinition(): void
    {
        $sql = Table::create('orders')
            ->column(Column::create('user_id', DataType::Int))
            ->index(Index::create('idx_user')->columns(['user_id']))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('CREATE TABLE `orders` (`user_id` INT NULL, INDEX `idx_user` (`user_id`))', $sql);
    }

    public function testAlterTableAddsAnIndex(): void
    {
        $sql = Table::alter('orders')->index(Index::create('idx_user')->columns(['user_id']))->toSql(new MariaDbDialect());

        $this->assertSame('ALTER TABLE `orders` ADD INDEX `idx_user` (`user_id`)', $sql);
    }

    /**
     * MariaDB has neither name: `JSON` is the text it checks with `JSON_VALID()`, and `TIMESTAMP` the
     * type it keeps a point in time in.
     */
    public function testJsonbAndTimestampTzTakeMariaDbsNames(): void
    {
        $dialect = new MariaDbDialect();

        $this->assertSame('`doc` JSON NULL', Column::create('doc', DataType::Jsonb)->toSql($dialect));
        $this->assertSame('`at` TIMESTAMP NULL', Column::create('at', DataType::TimestampTz)->toSql($dialect));
        $this->assertSame('`at` TIMESTAMP(3) NOT NULL', Column::create('at', DataType::TimestampTz)->precision(3)->nullable(false)->toSql($dialect));
        $this->assertSame('`p` DECIMAL(15,2) NULL', Column::create('p', DataType::Decimal)->precision(15, 2)->toSql($dialect));
        $this->assertSame('`doc` JSON NULL', Column::create('doc', DataType::Json)->toSql($dialect));
    }

    /** MariaDB takes a table's indexes inside it, and the operations of an ALTER TABLE in one statement but for the table's rename (#163). */
    public function testATableIsOneStatement(): void
    {
        $dialect = new MariaDbDialect();
        $created = Table::create('orders')
            ->column(Column::create('user_id', DataType::Int))
            ->index(Index::create('i')->columns(['user_id'])->ifNotExists())
            ->ifNotExists()
        ;
        $altered = Table::alter('orders')->renameColumn('a', 'b')->index(Index::create('i')->columns(['b'])->ifNotExists())->renameTo('o');

        $this->assertSame(['CREATE TABLE IF NOT EXISTS `orders` (`user_id` INT NULL, INDEX `i` (`user_id`))'], $created->toStatements($dialect));
        $this->assertSame(['ALTER TABLE `orders` RENAME COLUMN `a` TO `b`, ADD INDEX IF NOT EXISTS `i` (`b`)', 'ALTER TABLE `orders` RENAME TO `o`'], $altered->toStatements($dialect));
    }

    /** An index's name is one identifier, a dot in it included, wherever MariaDB names it (#128, #173). */
    public function testAnIndexNameIsOneIdentifier(): void
    {
        $dialect = new MariaDbDialect();

        $this->assertSame('CREATE INDEX `rep.ix` ON `rep_t` (`a`)', Index::create('rep.ix')->table('rep.t')->columns(['a'])->toSql($dialect));
        $this->assertSame('DROP INDEX `rep.ix` ON `rep_t`', Index::drop('rep.ix')->table('rep.t')->toSql($dialect));
        $this->assertSame(
            'CREATE TABLE `rep_t` (`a` INT NULL, INDEX `rep.ix` (`a`))',
            Table::create('rep.t')->column(Column::create('a', DataType::Int))->index(Index::create('rep.ix')->columns(['a']))->toSql($dialect)
        );
        $this->assertSame('ALTER TABLE `rep_t` ADD INDEX `rep.ix` (`a`)', Table::alter('rep.t')->index(Index::create('rep.ix')->columns(['a']))->toSql($dialect));
        $this->assertSame('ALTER TABLE `rep_t` DROP INDEX `rep.ix`', Table::alter('rep.t')->dropIndex('rep.ix')->toSql($dialect));
        $this->assertSame('ALTER TABLE `rep_t` DROP INDEX IF EXISTS `rep.ix`', Table::alter('rep.t')->dropIndex(Index::drop('rep.ix')->ifExists())->toSql($dialect));
    }

    public function testADeleteWithoutReturningRenders(): void
    {
        $this->assertSame('DELETE FROM `t`', Delete::create()->from('t')->toSql(new MariaDbDialect()));
    }

    public function testReturningOnAnUpdateIsRefusedWithoutAVersion(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage("MariaDB supports RETURNING on UPDATE from 13.0, and this dialect has no version; give it the server's, or build it with Dialect::fromPdo().");

        Update::create()->table('t')->set('a', 1)->returning('id')->toSql(new MariaDbDialect());
    }

    public function testAnUpdateWithoutReturningRenders(): void
    {
        $this->assertSame('UPDATE `t` SET `a` = 1', Update::create()->table('t')->set('a', 1)->toSql(new MariaDbDialect()));
    }

    /**
     * A subclass reaches the accessor, and gets the same renderer back the second time.
     *
     * That is the contract `docs/renderers.md` gives a dialect: the accessor is what a dialect
     * overrides, so it stays protected, and it builds its renderer once.
     *
     * @param class-string $renderer
     */
    #[DataProvider('mariaDbAccessorProvider')]
    public function testEachMariaDbAccessorBuildsItsRendererOnce(string $accessor, string $renderer): void
    {
        $dialect = new class extends MariaDbDialect {
            /** @return array{mixed, mixed} */
            public function twice(string $accessor): array
            {
                return [$this->{$accessor}(), $this->{$accessor}()];
            }
        };

        [$first, $second] = $dialect->twice($accessor);

        $this->assertInstanceOf($renderer, $first);
        $this->assertSame($first, $second);
    }

    /** @return array<string, array{string, class-string}> */
    public static function mariaDbAccessorProvider(): array
    {
        return [
            'insertRenderer' => ['insertRenderer', InsertRenderer::class],
            'updateRenderer' => ['updateRenderer', UpdateRenderer::class],
            'deleteRenderer' => ['deleteRenderer', DeleteRenderer::class],
            'schemaRenderer' => ['schemaRenderer', SchemaRenderer::class],
            'tableRenderer' => ['tableRenderer', TableRenderer::class],
            'indexRenderer' => ['indexRenderer', IndexRenderer::class],
            'uniqueKeyRenderer' => ['uniqueKeyRenderer', UniqueKeyRenderer::class],
            'mergeRenderer' => ['mergeRenderer', MergeRenderer::class],
            'binaryExpressionRenderer' => ['binaryExpressionRenderer', BinaryExpressionRenderer::class],
            'regexpExpressionRenderer' => ['regexpExpressionRenderer', RegexpExpressionRenderer::class],
            'columnRenderer' => ['columnRenderer', ColumnRenderer::class],
            'uuidInputExpressionRenderer' => ['uuidInputExpressionRenderer', UuidInputExpressionRenderer::class],
            'excludedExpressionRenderer' => ['excludedExpressionRenderer', ExcludedExpressionRenderer::class],
            'uuidOutputExpressionRenderer' => ['uuidOutputExpressionRenderer', UuidOutputExpressionRenderer::class],
            'selectRenderer' => ['selectRenderer', SelectRenderer::class],
            'setRenderer' => ['setRenderer', SetRenderer::class],
            'joinRenderer' => ['joinRenderer', JoinRenderer::class],
            'orderRenderer' => ['orderRenderer', OrderRenderer::class],
            'groupingExpressionRenderer' => ['groupingExpressionRenderer', GroupingExpressionRenderer::class],
            'windowRenderer' => ['windowRenderer', WindowRenderer::class],
            'viewRenderer' => ['viewRenderer', ViewRenderer::class],
            'sequenceRenderer' => ['sequenceRenderer', SequenceRenderer::class],
            'enumTypeRenderer' => ['enumTypeRenderer', EnumTypeRenderer::class],
            'privilegeRenderer' => ['privilegeRenderer', PrivilegeRenderer::class],
            'foreignKeyRenderer' => ['foreignKeyRenderer', ForeignKeyRenderer::class],
            'concatExpressionRenderer' => ['concatExpressionRenderer', ConcatExpressionRenderer::class],
            'castExpressionRenderer' => ['castExpressionRenderer', CastExpressionRenderer::class],
            'randomExpressionRenderer' => ['randomExpressionRenderer', RandomExpressionRenderer::class],
            'dateAddExpressionRenderer' => ['dateAddExpressionRenderer', DateAddExpressionRenderer::class],
            'stringAggExpressionRenderer' => ['stringAggExpressionRenderer', StringAggExpressionRenderer::class],
            'jsonExpressionRenderer' => ['jsonExpressionRenderer', JsonExpressionRenderer::class],
            'jsonTextExpressionRenderer' => ['jsonTextExpressionRenderer', JsonTextExpressionRenderer::class],
            'jsonContainsExpressionRenderer' => ['jsonContainsExpressionRenderer', JsonContainsExpressionRenderer::class],
            'jsonLengthExpressionRenderer' => ['jsonLengthExpressionRenderer', JsonLengthExpressionRenderer::class],
            'functionExpressionRenderer' => ['functionExpressionRenderer', FunctionExpressionRenderer::class],
        ];
    }

    public function testANameWithoutASchemaIsLeftAsItIs(): void
    {
        $dialect = new MariaDbDialect();

        $this->assertSame('users', $dialect->resolveTableName('users'));
        $this->assertSame('reporting_events', $dialect->resolveTableName('reporting.events'));
    }

    /** A dot of the name is no separator, so it stays where it is, escaped for the quoting that comes after (#174). */
    public function testAnEscapedDotIsNotFlattened(): void
    {
        $dialect = new MariaDbDialect();

        $this->assertSame('user\.rule', $dialect->resolveTableName('user\.rule'));
        $this->assertSame('auth_user\.rule', $dialect->resolveTableName('auth.user\.rule'));
        $this->assertSame('user\.rule.id', $dialect->resolveColumnReference('user\.rule.id'));
        $this->assertSame('auth_user\.rule.full\.name', $dialect->resolveColumnReference('auth.user\.rule.full\.name'));
        $this->assertSame('SELECT `auth_user.rule`.`full.name` FROM `auth_user.rule`', Select::create()->select('auth.user\.rule.full\.name')->from('auth.user\.rule')->toSql($dialect));
    }

    public function testAPlainInsertRenders(): void
    {
        $this->assertSame('INSERT INTO `t` (`a`) VALUES (1)', Insert::create()->into('t')->columns('a')->values(1)->toSql(new MariaDbDialect()));
    }

    public function testReturningFlattensSchemaPrefixes(): void
    {
        $dialect = new MariaDbDialect();

        $this->assertSame('DELETE FROM `t` RETURNING `rep_ev`.`id`', Delete::create()->from('t')->returning('rep.ev.id')->toSql($dialect));
        $this->assertSame('INSERT INTO `t` (`a`) VALUES (1) RETURNING `rep_ev`.`id`', Insert::create()->into('t')->columns('a')->values(1)->returning('rep.ev.id')->toSql($dialect));
    }

    public function testEachReturningRendersFromTheVersionThatBroughtIt(): void
    {
        $this->assertSame('INSERT INTO `t` (`a`) VALUES (1) RETURNING `a`', Insert::create()->into('t')->columns('a')->values(1)->returning('a')->toSql(new MariaDbDialect()));
        $this->assertSame('UPDATE `t` SET `a` = 1 RETURNING `a`', Update::create()->table('t')->set('a', 1)->returning('a')->toSql(new MariaDbDialect('13.0')));
        $this->assertSame('UPDATE `t` SET `a` = 1 RETURNING `a`', Update::create()->table('t')->set('a', 1)->returning('a')->toSql(new MariaDbDialect('13')));
        $this->assertSame('DELETE FROM `t` RETURNING `a`', Delete::create()->from('t')->returning('a')->toSql(new MariaDbDialect()));
    }

    public function testReturningOnAnUpdateIsRefusedBefore130(): void
    {
        $this->expectException(UnsupportedFeatureException::class);
        $this->expectExceptionMessage('MariaDB supports RETURNING on UPDATE from 13.0, and this dialect renders for 12.3.4.');

        Update::create()->table('t')->set('a', 1)->returning('a')->toSql(new MariaDbDialect('12.3.4'));
    }

    public function testAnAliasOnDeleteRenders(): void
    {
        $delete = Delete::create()->from('t', 'x')->where(Expression::eq('x.a', 1))->orderBy('x.a')->limit(1)->returning('x.a');

        $this->assertSame('DELETE FROM `t` AS `x` WHERE (`x`.`a` = 1) ORDER BY `x`.`a` ASC LIMIT 1 RETURNING `x`.`a`', $delete->toSql(new MariaDbDialect()));
    }

    public function testADeleteWithoutATableIsStillAskedForOne(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('DELETE requires a target table; call from().');

        Delete::create()->toSql(new MariaDbDialect());
    }

    /** The oldest version is a long-term release, and a dialect given none renders for it. */
    public function testTheDialectRendersFrom123(): void
    {
        $this->assertSame('12.3', MariaDbDialect::MINIMUM_VERSION);
        $this->assertTrue(new MariaDbDialect()->versionAtLeast('12.3'));
        $this->assertFalse(new MariaDbDialect()->versionAtLeast('12.3.1'));
        $this->assertSame('12.3.4', new MariaDbDialect('12.3.4-MariaDB-ubu2404')->version);
    }

    public function testAnOlderVersionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(MariaDbDialect::class . ' renders for version 12.3 and later, and 12.2.9 is before it.');

        new MariaDbDialect('12.2.9');
    }
}
