<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\ForeignKeyAction;
use Rak200\SqlBuilder\Common\Enum\Sort\Direction;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Grouping;
use Rak200\SqlBuilder\Common\Order;
use Rak200\SqlBuilder\Common\Window;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\AlterAlgorithm;
use Rak200\SqlBuilder\Ddl\Enum\AlterLock;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Enum\IndexMethod;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\ForeignKey;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\UniqueKey;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Merge;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Set;
use Rak200\SqlBuilder\Dml\Update;
use ReflectionEnumUnitCase;

/**
 * Every dialect's table of features against what its renderers do: a statement that uses a feature
 * renders exactly where the dialect supports the feature, and is refused everywhere else.
 *
 * The version gates read the table, so this holds them to the versions it gives; every other refusal
 * is a renderer's own, so this is what keeps the table in step with it.
 *
 * @internal
 */
#[CoversClass(Dialect::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class FeatureTest extends TestCase
{
    #[DataProvider('dialects')]
    public function testADialectRendersExactlyTheFeaturesItSupports(Dialect $dialect): void
    {
        foreach (Feature::cases() as $feature) {
            foreach (self::statements($feature) as $statement) {
                $this->assertSame($dialect->supports($feature), self::renders($statement, $dialect), $feature->name);
            }
        }
    }

    /**
     * Each dialect without a version, and at each version its table names, and MariaDB's with a schema
     * as a database.
     *
     * @return iterable<string, array{Dialect}>
     */
    public static function dialects(): iterable
    {
        foreach ([DefaultDialect::class, MariaDbDialect::class, PostgresDialect::class, SqliteDialect::class] as $class) {
            $versions = [null];

            foreach (Feature::cases() as $feature) {
                $since = new $class()->supportedSince($feature);
                $versions[] = is_string($since) ? $since : null;
            }

            foreach (array_unique($versions) as $version) {
                yield $class . ' ' . ($version ?? 'without a version') => [new $class($version)];
            }
        }

        yield MariaDbDialect::class . ' with a schema as a database' => [new MariaDbDialect(schemas: SchemaNames::Database)];
    }

    /** Every other feature is in each version a dialect takes, or in none. */
    public function testOneFeatureWaitsForAVersion(): void
    {
        $waiting = [];
        foreach ([MariaDbDialect::class, PostgresDialect::class, SqliteDialect::class] as $class) {
            foreach (Feature::cases() as $feature) {
                $since = new $class()->supportedSince($feature);
                if (is_string($since)) {
                    $waiting[] = [$class, $feature, $since];
                }
            }
        }

        $this->assertSame([[MariaDbDialect::class, Feature::UpdateReturning, '13.0']], $waiting);
    }

    /** A case that every dialect renders is deprecated, and stays so that code which asks still runs. */
    public function testACaseIsDeprecatedWhereEveryDialectRendersIt(): void
    {
        $dialects = [new MariaDbDialect(), new PostgresDialect(), new SqliteDialect()];

        foreach (Feature::cases() as $feature) {
            $this->assertSame(
                array_all($dialects, static fn (Dialect $dialect): bool => $dialect->supports($feature)),
                str_contains((string) new ReflectionEnumUnitCase(Feature::class, $feature->name)->getDocComment(), '@deprecated'),
                $feature->name
            );
        }
    }

    /**
     * The statements that use a feature, each building and rendering itself for the dialect given.
     *
     * @return list<Closure(Dialect): string>
     */
    private static function statements(Feature $feature): array
    {
        $insert = static fn (): Insert => Insert::create()->into('t')->columns('a')->values(1);
        $merge = static fn (): Merge => Merge::create()->into('t')->using('s')->on(Expr::eq('t.a', Expr::ref('s.a')))->whenMatchedDelete();
        $query = static fn (): Select => Select::create()->select('a')->from('t');
        $grouped = static fn (Grouping $grouping): Select => $query()->groupBy($grouping);
        $column = static fn (string $name): Column => Column::create($name, DataType::Int);
        $index = static fn (): Index => Index::create('i')->table('t');
        $key = static fn (): ForeignKey => ForeignKey::create('t_fk')->columns(['a'])->references('s', ['a']);

        return match ($feature) {
            Feature::OnDuplicateKeyUpdate => [static fn (Dialect $d): string => $insert()->onDuplicateKeyUpdate('a', 2)->toSql($d)],
            Feature::OnConflictConstraint => [static fn (Dialect $d): string => $insert()->onConflictConstraint('t_a_key')->doNothing()->toSql($d)],
            Feature::OnConflictWhere => [static fn (Dialect $d): string => $insert()->onConflict('a')->doUpdate(['a' => 2])->onConflictWhere(Expr::eq('a', 1))->toSql($d)],
            Feature::OnConflictUpdateWithoutTarget => [static fn (Dialect $d): string => $insert()->onConflict()->doUpdate(['a' => 2])->toSql($d)],
            Feature::InsertReturning => [static fn (Dialect $d): string => $insert()->returning('a')->toSql($d)],
            Feature::UpdateReturning => [static fn (Dialect $d): string => Update::create()->table('t')->set('a', 1)->returning('a')->toSql($d)],
            Feature::DeleteReturning => [static fn (Dialect $d): string => Delete::create()->from('t')->returning('a')->toSql($d)],
            Feature::DeleteAlias => [static fn (Dialect $d): string => Delete::create()->from('t', 'x')->where(Expr::eq('x.a', 1))->toSql($d)],
            Feature::UpdateFrom => [static fn (Dialect $d): string => Update::create()->table('t')->set('a', Expr::ref('s.a'))->from('s')->toSql($d)],
            Feature::DeleteUsing => [static fn (Dialect $d): string => Delete::create()->from('t')->using('s')->toSql($d)],
            Feature::UpdateOrderByLimit => [static fn (Dialect $d): string => Update::create()->table('t')->set('a', 1)->orderBy('a')->limit(1)->toSql($d)],
            Feature::DeleteOrderByLimit => [static fn (Dialect $d): string => Delete::create()->from('t')->orderBy('a')->limit(1)->toSql($d)],
            Feature::UpdateFromOrderBy => [static fn (Dialect $d): string => Update::create()->table('t')->set('a', Expr::ref('s.a'))->from('s')->orderBy('a')->toSql($d)],
            Feature::UpdateFromReturning => [static fn (Dialect $d): string => Update::create()->table('t')->set('a', Expr::ref('s.a'))->from('s')->returning('a')->toSql($d)],
            Feature::DeleteUsingOrderByLimit => [
                static fn (Dialect $d): string => Delete::create()->from('t')->using('s')->orderBy('a')->limit(1)->toSql($d),
                static fn (Dialect $d): string => Delete::create()->from('t')->using('s')->orderBy('a')->toSql($d),
                static fn (Dialect $d): string => Delete::create()->from('t')->using('s')->limit(1)->toSql($d),
            ],
            Feature::DeleteUsingReturning => [static fn (Dialect $d): string => Delete::create()->from('t')->using('s')->returning('a')->toSql($d)],
            Feature::Merge => [static fn (Dialect $d): string => $merge()->toSql($d)],
            Feature::MergeReturning => [static fn (Dialect $d): string => $merge()->returning('t.a')->toSql($d)],
            Feature::LateralJoin => [static fn (Dialect $d): string => Select::create()->from('t')->lateralJoin($query(), 'x', Expr::raw('TRUE'))->toSql($d)],
            Feature::FullJoin => [static fn (Dialect $d): string => Select::create()->from('t')->fullJoin('s', null, Expr::eq('t.a', Expr::ref('s.a')))->toSql($d)],
            Feature::Rollup => [static fn (Dialect $d): string => $grouped(Expr::rollup('a'))->toSql($d)],
            Feature::Cube => [static fn (Dialect $d): string => $grouped(Expr::cube('a'))->toSql($d)],
            Feature::GroupingSets => [static fn (Dialect $d): string => $grouped(Expr::groupingSets(['a'], []))->toSql($d)],
            Feature::GroupsFrame => [static fn (Dialect $d): string => Select::create()->from('t')->select(Expr::over(Expr::sum('a'), Window::create()->orderBy('a')->groups('UNBOUNDED PRECEDING')))->toSql($d)],
            Feature::RowLocking => [
                static fn (Dialect $d): string => $query()->forUpdate()->toSql($d),
                static fn (Dialect $d): string => $query()->forShare()->toSql($d),
                static fn (Dialect $d): string => $query()->forUpdate()->noWait()->toSql($d),
            ],
            Feature::LockSkipLocked => [
                static fn (Dialect $d): string => $query()->forUpdate()->skipLocked()->toSql($d),
                static fn (Dialect $d): string => $query()->forShare()->skipLocked()->toSql($d),
            ],
            Feature::LockOf => [
                static fn (Dialect $d): string => $query()->forUpdate('t')->toSql($d),
                static fn (Dialect $d): string => $query()->forShare('t')->noWait()->toSql($d),
            ],
            Feature::LockWithGrouping => [
                static fn (Dialect $d): string => $query()->groupBy('a')->forUpdate()->toSql($d),
                static fn (Dialect $d): string => $query()->having(Expr::gt(Expr::count(), 1))->forUpdate()->toSql($d),
                static fn (Dialect $d): string => $query()->distinct()->forShare()->toSql($d),
            ],
            Feature::LockInSetOperation => [
                static fn (Dialect $d): string => Set::create($query()->forUpdate())->union($query())->toSql($d),
                static fn (Dialect $d): string => Set::create($query())->except($query()->forShare())->toSql($d),
            ],
            Feature::ExceptAll => [
                static fn (Dialect $d): string => Set::create($query())->except($query(), all: true)->toSql($d),
                static fn (Dialect $d): string => Set::create($query())->union($query())->except(Set::create($query())->except($query(), all: true))->toSql($d),
            ],
            Feature::DistinctOn => [
                static fn (Dialect $d): string => $query()->distinctOn('a')->orderBy('a')->toSql($d),
                static fn (Dialect $d): string => $query()->distinct()->distinctOn('a', Expr::raw('1'))->toSql($d),
            ],
            Feature::IntersectAll => [
                static fn (Dialect $d): string => Set::create($query())->intersect($query(), all: true)->toSql($d),
                static fn (Dialect $d): string => Set::create($query())->union($query(), all: true)->intersect($query(), all: true)->toSql($d),
            ],
            Feature::CaseInsensitiveRegexp => [static fn (Dialect $d): string => $query()->where(Expr::regexp('a', '^b', caseInsensitive: true))->toSql($d)],
            Feature::IndexInTable => [
                static fn (Dialect $d): string => Table::create('t')->column($column('a'))->index(Index::create('t_a')->columns(['a']))->toSql($d),
                static fn (Dialect $d): string => Table::alter('t')->index(Index::create('t_a')->columns(['a']))->toSql($d),
                static fn (Dialect $d): string => Table::alter('t')->dropIndex('t_a')->toSql($d),
            ],
            Feature::IndexExpression => [static fn (Dialect $d): string => $index()->columns([Expr::func('LOWER', 'a')])->toSql($d)],
            Feature::DescendingIndex => [static fn (Dialect $d): string => $index()->columns([new Order('a', Direction::DESC)])->toSql($d)],
            Feature::IndexNullsPlacement => [
                static fn (Dialect $d): string => $index()->columns([new Order('a')->nullsFirst()])->toSql($d),
                static fn (Dialect $d): string => $index()->columns([new Order('a', Direction::DESC)->nullsLast()])->toSql($d),
            ],
            Feature::PartialIndex => [static fn (Dialect $d): string => $index()->columns(['a'])->where(Expr::isNull('b'))->toSql($d)],
            Feature::IndexInclude => [static fn (Dialect $d): string => $index()->columns(['a'])->include(['b'])->toSql($d)],
            Feature::NonBTreeIndex => array_values(array_map(
                static fn (IndexMethod $method): Closure => static fn (Dialect $d): string => $index()->columns(['a'])->using($method)->toSql($d),
                array_filter(IndexMethod::cases(), static fn (IndexMethod $method): bool => $method !== IndexMethod::BTree)
            )),
            Feature::ConcurrentIndex => [
                static fn (Dialect $d): string => $index()->columns(['a'])->concurrently()->toSql($d),
                static fn (Dialect $d): string => Index::drop('i')->table('t')->concurrently()->toSql($d),
            ],
            Feature::ModifyColumn => [static fn (Dialect $d): string => Table::alter('t')->modifyColumn($column('a'))->toSql($d)],
            Feature::VirtualGeneratedColumn => [
                static fn (Dialect $d): string => Table::create('t')->column($column('a'))->column($column('b')->generatedAs(Expr::add(Expr::ref('a'), 1)))->toSql($d),
            ],
            Feature::ModifyGeneratedColumn => [
                static fn (Dialect $d): string => Table::alter('t')->modifyColumn($column('b')->generatedAs(Expr::add(Expr::ref('a'), 1), stored: true))->toSql($d),
            ],
            Feature::RenameColumn => [
                static fn (Dialect $d): string => Table::alter('t')->renameColumn('a', 'b')->toSql($d),
                static fn (Dialect $d): string => implode('; ', Table::alter('t')->renameColumn('a', 'b')->addColumn($column('c'))->toStatements($d)),
            ],
            Feature::RenameWithOtherChanges => [static fn (Dialect $d): string => Table::alter('t')->renameColumn('a', 'b')->addColumn($column('c'))->toSql($d)],
            Feature::RedefineForeignKey => [static fn (Dialect $d): string => Table::alter('t')->dropConstraint($key())->constraint($key()->onDelete(ForeignKeyAction::CASCADE))->toSql($d)],
            Feature::NotValidConstraint => [
                static fn (Dialect $d): string => Table::alter('t')->constraint($key()->notValid())->toSql($d),
                static fn (Dialect $d): string => Table::alter('t')->constraint(Check::create('t_ck')->condition('a > 0')->notValid())->toSql($d),
                static fn (Dialect $d): string => Table::alter('t')->validateConstraint('t_fk')->toSql($d),
            ],
            Feature::AlterLockAlgorithm => [
                static fn (Dialect $d): string => Table::alter('t')->dropColumn('a')->lock(AlterLock::None)->toSql($d),
                static fn (Dialect $d): string => Table::alter('t')->dropColumn('a')->algorithm(AlterAlgorithm::Instant)->toSql($d),
                static fn (Dialect $d): string => implode('; ', Table::alter('t')->index($index()->columns(['a']))->lock(AlterLock::None)->toStatements($d)),
            ],
            Feature::EnumColumn => array_map(
                static fn (DataType $type): Closure => static fn (Dialect $d): string => Column::create('a', $type)->values(['x'])->toSql($d),
                [DataType::Enum, DataType::Set]
            ),
            Feature::UnsignedColumn => [
                static fn (Dialect $d): string => $column('a')->unsigned()->toSql($d),
                static fn (Dialect $d): string => Table::alter('t')->addColumn($column('a')->unsigned())->toSql($d),
            ],
            Feature::ColumnCharset => [static fn (Dialect $d): string => Column::create('a', DataType::Text)->charset('ascii')->toSql($d)],
            Feature::TableCharset => [
                static fn (Dialect $d): string => Table::create('t')->column($column('a'))->charset('ascii')->toSql($d),
                static fn (Dialect $d): string => implode('; ', Table::create('t')->column($column('a'))->charset('ascii')->toStatements($d)),
                static fn (Dialect $d): string => Table::alter('t')->charset('ascii')->toSql($d),
                static fn (Dialect $d): string => implode('; ', Table::alter('t')->charset('ascii')->toStatements($d)),
            ],
            Feature::OnUpdateCurrentTimestamp => [static fn (Dialect $d): string => Column::create('a', DataType::Timestamp)->onUpdateCurrentTimestamp()->toSql($d)],
            Feature::Comments => [
                static fn (Dialect $d): string => implode('; ', Table::create('t')->column($column('a'))->comment('x')->toStatements($d)),
                static fn (Dialect $d): string => implode('; ', Table::create('t')->column($column('a')->comment('x'))->toStatements($d)),
                static fn (Dialect $d): string => implode('; ', Table::alter('t')->comment('x')->toStatements($d)),
                static fn (Dialect $d): string => implode('; ', Table::alter('t')->addColumn($column('a')->comment('x'))->toStatements($d)),
            ],
            Feature::CommentInTable => [
                static fn (Dialect $d): string => Table::create('t')->column($column('a'))->comment('x')->toSql($d),
                static fn (Dialect $d): string => Table::create('t')->column($column('a')->comment('x'))->toSql($d),
                static fn (Dialect $d): string => Table::alter('t')->comment('x')->toSql($d),
                static fn (Dialect $d): string => Table::alter('t')->addColumn($column('a')->comment('x'))->toSql($d),
                static fn (Dialect $d): string => $column('a')->comment('x')->toSql($d),
            ],
            Feature::ForeignKeySetDefault => [
                static fn (Dialect $d): string => ForeignKey::create('t_fk')->columns(['a'])->references('s', ['a'])->onDelete(ForeignKeyAction::SET_DEFAULT)->toSql($d),
                static fn (Dialect $d): string => ForeignKey::create('t_fk')->columns(['a'])->references('s', ['a'])->onUpdate(ForeignKeyAction::SET_DEFAULT)->toSql($d),
            ],
            Feature::NullsDistinct => [
                static fn (Dialect $d): string => UniqueKey::create('t_uq')->columns(['a'])->nullsDistinct()->toSql($d),
                static fn (Dialect $d): string => UniqueKey::create('t_uq')->columns(['a'])->nullsNotDistinct()->toSql($d),
            ],
            Feature::ViewIfNotExists => [static fn (Dialect $d): string => View::create('v')->ifNotExists()->query($query())->toSql($d)],
            Feature::TemporaryView => [static fn (Dialect $d): string => View::create('v')->temporary()->query($query())->toSql($d)],
            Feature::Schemas => [
                static fn (Dialect $d): string => Schema::create('s')->toSql($d),
                static fn (Dialect $d): string => Schema::alter('s')->renameTo('r')->toSql($d),
                static fn (Dialect $d): string => Schema::drop('s')->toSql($d),
            ],
            Feature::Sequences => [
                static fn (Dialect $d): string => Sequence::create('seq')->toSql($d),
                static fn (Dialect $d): string => Select::create()->select(Sequence::create('seq')->nextVal())->toSql($d),
            ],
            Feature::DropSequenceCascade => [
                static fn (Dialect $d): string => Sequence::drop('seq')->cascade()->toSql($d),
                static fn (Dialect $d): string => Sequence::drop('seq')->restrict()->toSql($d),
            ],
            Feature::EnumTypes => [
                static fn (Dialect $d): string => EnumType::create('e')->values(['a'])->toSql($d),
                static fn (Dialect $d): string => EnumType::alter('e')->addValue('b')->toSql($d),
                static fn (Dialect $d): string => EnumType::drop('e')->toSql($d),
            ],
            Feature::Privileges => [
                static fn (Dialect $d): string => Grant::create(Privilege::Select)->on('t')->to('u')->toSql($d),
                static fn (Dialect $d): string => Revoke::create(Privilege::All)->on('t')->from('u')->toSql($d),
                static fn (Dialect $d): string => Grant::create(Privilege::Select)->on('t')->to('u')->withGrantOption()->toSql($d),
                static fn (Dialect $d): string => Revoke::create(Privilege::Select)->on('t')->from('u')->withGrantOption()->toSql($d),
                static fn (Dialect $d): string => Revoke::create(Privilege::All)->on('t')->from('u')->grantOptionOnly()->toSql($d),
                static fn (Dialect $d): string => implode('; ', Revoke::create(Privilege::All)->on('t')->from('u')->withGrantOption()->toStatements($d)),
            ],
            Feature::SequencePrivileges => [
                static fn (Dialect $d): string => Grant::create(Privilege::Usage)->onSequence('s')->to('u')->toSql($d),
                static fn (Dialect $d): string => Grant::create(Privilege::Usage)->onAllSequences('s')->to('u')->toSql($d),
                static fn (Dialect $d): string => Revoke::create(Privilege::Usage)->onFutureSequences('s')->from('u')->toSql($d),
            ],
            Feature::GrantOptionPerPrivilege => [static fn (Dialect $d): string => Revoke::create(Privilege::Select)->on('t')->from('u')->grantOptionOnly()->toSql($d)],
            Feature::RevokeAllWithGrantOption => [static fn (Dialect $d): string => Revoke::create(Privilege::All)->on('t')->from('u')->withGrantOption()->toSql($d)],
            Feature::RevokeCascade => [static fn (Dialect $d): string => Revoke::create(Privilege::Select)->on('t')->from('u')->cascade()->toSql($d)],
            Feature::AllTablesPrivileges => [
                static fn (Dialect $d): string => Grant::create(Privilege::Select)->onAllTables('s')->to('u')->toSql($d),
                static fn (Dialect $d): string => Revoke::create(Privilege::Select)->onAllTables('s')->from('u')->toSql($d),
            ],
            Feature::FutureTablesPrivileges => [static fn (Dialect $d): string => Grant::create(Privilege::Select)->onFutureTables('s')->to('u')->toSql($d)],
            Feature::SchemaPrivileges => [static fn (Dialect $d): string => Grant::create(Privilege::Usage)->onSchema('s')->to('u')->toSql($d)],
            Feature::TruncatePrivilege => [static fn (Dialect $d): string => Grant::create(Privilege::Truncate)->on('t')->to('u')->toSql($d)],
            Feature::DefinitionPrivileges => array_map(
                static fn (Privilege $privilege): Closure => static fn (Dialect $d): string => Grant::create($privilege)->on('t')->to('u')->toSql($d),
                [Privilege::Create, Privilege::Alter, Privilege::Drop, Privilege::Index, Privilege::CreateView, Privilege::ShowView]
            ),
            Feature::AllPrivilegesOnColumns => [static fn (Dialect $d): string => Grant::create(Privilege::All)->on('t')->columns(['a'])->to('u')->toSql($d)],
            Feature::UserHost => [static fn (Dialect $d): string => Grant::create(Privilege::Select)->on('t')->to('u', 'localhost')->toSql($d)],
        };
    }

    /** Whether a statement renders on a dialect, rather than being refused. */
    private static function renders(Closure $statement, Dialect $dialect): bool
    {
        try {
            $statement($dialect);

            return true;
        } catch (UnsupportedFeatureException) {
            return false;
        }
    }
}
