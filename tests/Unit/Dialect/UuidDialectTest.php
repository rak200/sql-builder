<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Dialect;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Enum\Operator\Binary as BinaryOperator;
use Rak200\SqlBuilder\Common\Expr as Expression;
use Rak200\SqlBuilder\Common\Expression\UuidInput;
use Rak200\SqlBuilder\Common\Expression\UuidOutput;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Ddl\Column as ColumnDefinition;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\NativeUuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\UuidOutputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\UuidStorage;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\UuidInputExpressionRenderer as DefaultUuidInputExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Update;
use Rak200\SqlBuilder\Prepared\Binder;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Stringable;

/**
 * @internal
 */
#[CoversClass(UuidInputExpressionRenderer::class)]
#[CoversClass(UuidOutputExpressionRenderer::class)]
#[CoversClass(NativeUuidInputExpressionRenderer::class)]
#[CoversClass(\Rak200\SqlBuilder\Dialect\Postgres\Renderer\UuidInputExpressionRenderer::class)]
#[CoversClass(DefaultUuidInputExpressionRenderer::class)]
#[CoversClass(Binder::class)]
#[CoversClass(PreparedStatement::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(PostgresDialect::class)]
final class UuidDialectTest extends TestCase
{
    private const UUID = 'a1b2c3d4-e5f6-7788-99aa-bbccddeeff00';

    private const REFUSAL = 'The value in Expr::uuid() is not a UUID, which is 32 hexadecimal digits with or without hyphens between them; MariaDB can read any other text as NULL or as another UUID, without an error.';

    // --- INSERT VALUES ----------------------------------------------------

    public function testInsertValueWrappingDefault(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(Expression::uuid(self::UUID), 'alice')
            ->toSql(new DefaultDialect())
        ;

        $this->assertSame(
            "INSERT INTO `users` (`id`, `name`) VALUES ('" . self::UUID . "', 'alice')",
            $sql
        );
    }

    public function testInsertValueWrappingPostgresCasts(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(Expression::uuid(self::UUID), 'alice')
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame(
            'INSERT INTO "users" ("id", "name") VALUES (\'' . self::UUID . '\'::uuid, \'alice\')',
            $sql
        );
    }

    public function testInsertValueOnMariaDbConvertsTheTextToBytes(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id', 'name')
            ->values(Expression::uuid(self::UUID), 'alice')
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame(
            "INSERT INTO `users` (`id`, `name`) VALUES (UNHEX(REPLACE('" . self::UUID . "', '-', '')), 'alice')",
            $sql
        );
    }

    // --- UPDATE SET -------------------------------------------------------

    public function testUpdateSetUuidValueOnMariaDb(): void
    {
        $sql = Update::create()
            ->table('users')
            ->set('id', Expression::uuid(self::UUID))
            ->where(Expression::binary('legacy_id', BinaryOperator::Eq, 1))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame(
            "UPDATE `users` SET `id` = UNHEX(REPLACE('" . self::UUID . "', '-', '')) WHERE (`legacy_id` = 1)",
            $sql
        );
    }

    // --- WHERE comparison -------------------------------------------------

    public function testWhereComparisonOnPostgresCastsRightSide(): void
    {
        $sql = Select::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, Expression::uuid(self::UUID)))
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT * FROM "users" WHERE ("id" = \'' . self::UUID . '\'::uuid)',
            $sql
        );
    }

    public function testWhereComparisonOnMariaDbWrapsRightSide(): void
    {
        $sql = Select::create()
            ->from('users')
            ->where(Expression::binary('id', BinaryOperator::Eq, Expression::uuid(self::UUID)))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame(
            "SELECT * FROM `users` WHERE (`id` = UNHEX(REPLACE('" . self::UUID . "', '-', '')))",
            $sql
        );
    }

    // --- JOIN ON between two UUID columns --------------------------------

    public function testJoinOnTwoUuidColumnsStaysBareEverywhere(): void
    {
        $join = Expression::binary('u.id', BinaryOperator::Eq, 'o.user_id');
        $builder = fn () => Select::create()
            ->from('users', 'u')
            ->join('orders', 'o', $join)
        ;

        $this->assertSame(
            'SELECT * FROM `users` AS `u` INNER JOIN `orders` AS `o` ON (`u`.`id` = `o`.`user_id`)',
            $builder()->toSql(new DefaultDialect())
        );
        $this->assertSame(
            'SELECT * FROM "users" AS "u" INNER JOIN "orders" AS "o" ON ("u"."id" = "o"."user_id")',
            $builder()->toSql(new PostgresDialect())
        );
        $this->assertSame(
            'SELECT * FROM `users` AS `u` INNER JOIN `orders` AS `o` ON (`u`.`id` = `o`.`user_id`)',
            $builder()->toSql(new MariaDbDialect())
        );
    }

    // --- SELECT projection -----------------------------------------------

    public function testSelectProjectionDefaultPassesThrough(): void
    {
        $sql = Select::create()
            ->select(Expression::uuidColumn('id', 'user_id'))
            ->from('users')
            ->toSql(new DefaultDialect())
        ;

        $this->assertSame('SELECT `id` AS `user_id` FROM `users`', $sql);
    }

    public function testSelectProjectionPostgresPassesThrough(): void
    {
        $sql = Select::create()
            ->select(Expression::uuidColumn('id', 'user_id'))
            ->from('users')
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame('SELECT "id" AS "user_id" FROM "users"', $sql);
    }

    public function testSelectProjectionMariaDbDecodesTheBytes(): void
    {
        $sql = Select::create()
            ->select(Expression::uuidColumn('id', 'user_id'))
            ->from('users')
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT ' . self::decoded('`id`') . ' AS `user_id` FROM `users`', $sql);
    }

    public function testAnUnaliasedUuidColumnKeepsItsNameOnMariaDb(): void
    {
        $sql = Select::create()
            ->select(Expression::uuidColumn('id'))
            ->from('users')
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT ' . self::decoded('`id`') . ' AS `id` FROM `users`', $sql);
    }

    public function testAQualifiedUuidColumnKeepsTheLastPartOfItsNameOnMariaDb(): void
    {
        $sql = Select::create()
            ->select(Expression::uuidColumn('u.id'))
            ->from('users', 'u')
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT ' . self::decoded('`u`.`id`') . ' AS `id` FROM `users` AS `u`', $sql);
        $this->assertSame(
            'SELECT ' . self::decoded('`u`.`old.id`') . ' AS `old.id` FROM `users` AS `u`',
            Select::create()->select(Expression::uuidColumn('u.old\.id'))->from('users', 'u')->toSql(new MariaDbDialect())
        );
    }

    public function testAColumnReferenceKeepsItsNameOnMariaDb(): void
    {
        $this->assertSame(
            self::decoded('`u`.`id`') . ' AS `id`',
            new UuidOutput(new ColumnReference('u.id'))->toSql(new MariaDbDialect())
        );
    }

    public function testAnUnaliasedUuidColumnTakesNoAliasWhereItIsNotDecoded(): void
    {
        $this->assertSame('SELECT `id` FROM `users`', Select::create()->select(Expression::uuidColumn('id'))->from('users')->toSql(new DefaultDialect()));
        $this->assertSame('SELECT "id" FROM "users"', Select::create()->select(Expression::uuidColumn('id'))->from('users')->toSql(new PostgresDialect()));
    }

    public function testADecodedUuidColumnTakesNoNameOutsideTheProjectionOnMariaDb(): void
    {
        $sql = Select::create()
            ->select('name')
            ->from('users')
            ->orderBy(Expression::uuidColumn('id'))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame('SELECT `name` FROM `users` ORDER BY ' . self::decoded('`id`') . ' ASC', $sql);
    }

    public function testReturningADecodedUuidKeepsItsNameOnMariaDb(): void
    {
        $sql = Insert::create()
            ->into('users')
            ->columns('id')
            ->values(Expression::uuid(self::UUID))
            ->returning(Expression::uuidColumn('id'))
            ->toSql(new MariaDbDialect())
        ;

        $this->assertSame(
            "INSERT INTO `users` (`id`) VALUES (UNHEX(REPLACE('" . self::UUID . "', '-', ''))) RETURNING " . self::decoded('`id`') . ' AS `id`',
            $sql
        );
    }

    // --- prepare() across dialects ---------------------------------------

    public function testPrepareDefaultEmitsBarePlaceholder(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary(
                'id',
                BinaryOperator::Eq,
                Expression::uuid(Expression::param('uid', self::UUID))
            ))
            ->prepare(new DefaultDialect())
        ;

        $this->assertSame(
            'SELECT * FROM `users` WHERE (`id` = ?)',
            $stmt->sql
        );
        $this->assertSame([self::UUID], $stmt->parameters);
    }

    public function testPreparePostgresCastsPlaceholder(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary(
                'id',
                BinaryOperator::Eq,
                Expression::uuid(Expression::param('uid', self::UUID))
            ))
            ->prepare(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT * FROM "users" WHERE ("id" = ?::uuid)',
            $stmt->sql
        );
        $this->assertSame([self::UUID], $stmt->parameters);
    }

    public function testPrepareMariaDbWrapsPlaceholder(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary(
                'id',
                BinaryOperator::Eq,
                Expression::uuid(Expression::param('uid', self::UUID))
            ))
            ->prepare(new MariaDbDialect())
        ;

        $this->assertSame(
            "SELECT * FROM `users` WHERE (`id` = UNHEX(REPLACE(?, '-', '')))",
            $stmt->sql
        );
        $this->assertSame([self::UUID], $stmt->parameters);
    }

    public function testPreparePostgresPositionalKey(): void
    {
        $stmt = Select::create()
            ->from('users')
            ->where(Expression::binary(
                'id',
                BinaryOperator::Eq,
                Expression::uuid(Expression::param(1, self::UUID))
            ))
            ->prepare(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT * FROM "users" WHERE ("id" = ?::uuid)',
            $stmt->sql
        );
        $this->assertSame([self::UUID], $stmt->parameters);
    }

    // --- Postgres no-cast for column-ref inner ---------------------------

    public function testPostgresDoesNotCastWhenInnerIsColumnReference(): void
    {
        $sql = Select::create()
            ->from('users', 'u')
            ->join('orders', 'o', Expression::binary(
                'u.id',
                BinaryOperator::Eq,
                Expression::uuid(Expression::ref('o.user_id'))
            ))
            ->toSql(new PostgresDialect())
        ;

        $this->assertSame(
            'SELECT * FROM "users" AS "u" INNER JOIN "orders" AS "o" ON ("u"."id" = "o"."user_id")',
            $sql
        );
    }

    // --- a value that is not a UUID --------------------------------------

    /**
     * MariaDB reads a text that is not a UUID as NULL or as another UUID, without an error (#216), so
     * its dialect refuses one on each way in.
     *
     * @param callable(mixed): mixed $give
     */
    #[DataProvider('valuesThatAreNoUuid')]
    public function testAValueThatIsNoUuidIsRefusedOnMariaDb(callable $give, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::REFUSAL);

        $give($value);
    }

    /** @return iterable<string, array{callable(mixed): mixed, mixed}> */
    public static function valuesThatAreNoUuid(): iterable
    {
        $values = [
            'a word' => 'not-a-uuid',
            'a wrong letter' => 'g1b2c3d4-e5f6-7788-99aa-bbccddeeff00',
            'cut short' => 'a1b2c3d4-e5f6-7788',
            'a digit short' => substr(self::UUID, 0, -1),
            'a digit more' => self::UUID . '0',
            'a space before it' => ' ' . self::UUID,
            'a line end after it' => self::UUID . "\n",
            'a hyphen before it' => '-' . self::UUID,
            'a hyphen after it' => self::UUID . '-',
            'braces' => '{' . self::UUID . '}',
            'its 16 bytes' => hex2bin(str_replace('-', '', self::UUID)),
            'no text' => '',
            'hyphens alone' => '----',
            'an integer' => 12345678,
            'a float' => 1.5,
            'a boolean' => true,
        ];

        foreach (UuidStorage::cases() as $storage) {
            foreach (self::waysIn(new MariaDbDialect(uuids: $storage)) as $way => $give) {
                foreach ($values as $what => $value) {
                    yield "{$what}, {$way}, {$storage->name}" => [$give, $value];
                }
            }
        }
    }

    /** What the server reads as the UUID it is goes in as it was written, and NULL stays NULL. */
    #[DataProvider('valuesThatAreUuids')]
    public function testAUuidGoesInAsItWasWrittenOnMariaDb(mixed $value, ?string $written): void
    {
        $literal = $written === null ? 'NULL' : "'{$written}'";

        foreach (UuidStorage::cases() as $storage) {
            $id = $storage === UuidStorage::Native ? "CAST({$literal} AS UUID)" : "UNHEX(REPLACE({$literal}, '-', ''))";

            foreach (self::waysIn(new MariaDbDialect(uuids: $storage)) as $way => $give) {
                $this->assertSame($way === 'inline' ? "SELECT * FROM `users` WHERE (`id` = {$id})" : [$written], $give($value), "{$way}, {$storage->name}");
            }
        }
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function valuesThatAreUuids(): iterable
    {
        $digits = str_replace('-', '', self::UUID);

        yield 'as it is written' => [self::UUID, self::UUID];

        yield 'upper case' => [strtoupper(self::UUID), strtoupper(self::UUID)];

        yield 'without hyphens' => [$digits, $digits];

        yield 'hyphens in other places' => [implode('-', str_split($digits, 4)), implode('-', str_split($digits, 4))];

        yield 'hyphens side by side' => [implode('--', str_split($digits)), implode('--', str_split($digits))];

        yield 'an object that is written as one' => [self::written(self::UUID), self::UUID];

        yield 'no value' => [null, null];
    }

    /** PostgreSQL refuses such a text itself, and the others keep the text, so none of them is asked to. */
    #[DataProvider('dialectsThatRefuseNothing')]
    public function testTheOtherDialectsTakeAnyText(Dialect $dialect, string $sql): void
    {
        foreach (self::waysIn($dialect) as $way => $give) {
            $this->assertSame($way === 'inline' ? $sql : ['not-a-uuid'], $give('not-a-uuid'), $way);
        }
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function dialectsThatRefuseNothing(): iterable
    {
        yield 'default' => [new DefaultDialect(), "SELECT * FROM `users` WHERE (`id` = 'not-a-uuid')"];

        yield 'PostgreSQL' => [new PostgresDialect(), 'SELECT * FROM "users" WHERE ("id" = \'not-a-uuid\'::uuid)'];

        yield 'SQLite' => [new SqliteDialect(), "SELECT * FROM `users` WHERE (`id` = 'not-a-uuid')"];
    }

    /** A dialect of another engine refuses what that engine would not keep, on the same ways in. */
    #[DataProvider('dialectsWithARefusalOfTheirOwn')]
    public function testADialectIsAskedAboutEveryValue(Dialect $dialect): void
    {
        foreach (self::waysIn($dialect) as $way => $give) {
            try {
                $give(self::written(self::UUID));
                $this->fail("{$way}: the dialect was not asked.");
            } catch (InvalidArgumentException $refusal) {
                $this->assertSame('asked of ' . self::UUID, $refusal->getMessage(), $way);
            }
        }
    }

    /** @return iterable<string, array{Dialect}> */
    public static function dialectsWithARefusalOfTheirOwn(): iterable
    {
        yield 'default' => [new class extends DefaultDialect {
            public function checkUuid(bool|float|int|string|null $value): void
            {
                $value === null || throw new InvalidArgumentException("asked of {$value}");
            }
        }];

        yield 'PostgreSQL' => [new class extends PostgresDialect {
            public function checkUuid(bool|float|int|string|null $value): void
            {
                $value === null || throw new InvalidArgumentException("asked of {$value}");
            }
        }];
    }

    /** A column's value, or a function's, is known to the server alone. */
    public function testAnyOtherExpressionIsLeftToTheServerOnMariaDb(): void
    {
        $function = Expression::uuid(Expression::func('TRIM', Expression::param('id', ' x ')));
        $statement = self::byId($function)->prepare(new MariaDbDialect());

        $this->assertSame("SELECT * FROM `users` WHERE (`id` = UNHEX(REPLACE(TRIM(?), '-', '')))", $statement->sql);
        $this->assertSame([' y '], $statement->bind('id', ' y ')->parameters);
        $this->assertSame(
            "SELECT * FROM `users` WHERE (`id` = UNHEX(REPLACE(`legacy`, '-', '')))",
            self::byId(Expression::uuid(Expression::ref('legacy')))->toSql(new MariaDbDialect())
        );
    }

    /** The value a key carries is the one of its first appearance, whichever of them is in the wrapper. */
    public function testAKeyIsCheckedByTheValueItCarriesOnMariaDb(): void
    {
        $query = Select::create()->from('users')
            ->where(Expression::eq('note', Expression::param('id', 'a note')))
            ->andWhere(Expression::eq('id', Expression::uuid(Expression::param('id', self::UUID))))
        ;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::REFUSAL);

        $query->prepare(new MariaDbDialect());
    }

    public function testARefusedValueLeavesTheStatementAsItWasOnMariaDb(): void
    {
        $statement = Select::create()->from('users')
            ->where(Expression::eq('id', Expression::uuid(Expression::param('id', self::UUID))))
            ->andWhere(Expression::eq('note', Expression::param('note', 'a note')))
            ->andWhere(Expression::eq('parent', Expression::uuid(Expression::param('id'))))
            ->prepare(new MariaDbDialect())
        ;

        try {
            $statement->bind('id', 'not-a-uuid');
            $this->fail('A text that is no UUID was bound.');
        } catch (InvalidArgumentException) {
            $this->assertSame([self::UUID, 'a note', self::UUID], $statement->parameters);
        }

        $this->assertSame([self::UUID, 'not-a-uuid', self::UUID], $statement->bind('note', 'not-a-uuid')->parameters, 'a key of its own takes any text');
    }

    // --- MariaDB's own UUID type -----------------------------------------

    public function testMariaDbKeepsAUuidInItsBytesUnlessToldOtherwise(): void
    {
        $native = new MariaDbDialect('13.1', uuids: UuidStorage::Native);

        $this->assertSame(UuidStorage::Binary, new MariaDbDialect('13.1')->uuids);
        $this->assertSame([UuidStorage::Native, '13.1'], [$native->uuids, $native->version]);
    }

    /**
     * MariaDB's own type takes the text of a UUID, cast where it is a literal or a placeholder, and
     * gives it back, so a column is read as it is (#215).
     *
     * @param Closure(Dialect): string $render
     */
    #[DataProvider('statementsOnMariaDbsOwnType')]
    public function testMariaDbsOwnTypeTakesTheTextAndGivesItBack(string $sql, Closure $render): void
    {
        $this->assertSame($sql, $render(new MariaDbDialect(uuids: UuidStorage::Native)));
    }

    /** @return iterable<string, array{string, Closure(Dialect): string}> */
    public static function statementsOnMariaDbsOwnType(): iterable
    {
        $cast = "CAST('" . self::UUID . "' AS UUID)";
        $select = static fn (ExpressionInterface $what): Select => Select::create()->select($what)->from('users', 'u');

        yield 'a literal' => ["SELECT * FROM `users` WHERE (`id` = {$cast})", static fn (Dialect $dialect): string => self::byId(Expression::uuid(self::UUID))->toSql($dialect)];

        yield 'a placeholder' => ['SELECT * FROM `users` WHERE (`id` = CAST(? AS UUID))', static fn (Dialect $dialect): string => self::byId(Expression::uuid(self::UUID))->prepare($dialect)->sql];

        yield 'a key' => ['SELECT * FROM `users` WHERE (`id` = CAST(? AS UUID))', static fn (Dialect $dialect): string => self::byId(Expression::uuid(Expression::param('id')))->prepare($dialect)->sql];

        yield 'a column, which a cast would keep from its index' => ['SELECT * FROM `users` WHERE (`id` = `legacy`)', static fn (Dialect $dialect): string => self::byId(Expression::uuid(Expression::ref('legacy')))->toSql($dialect)];

        yield 'a function, whose value the server knows' => ['SELECT * FROM `users` WHERE (`id` = TRIM(?))', static fn (Dialect $dialect): string => self::byId(Expression::uuid(Expression::func('TRIM', Expression::param('id', ' x '))))->prepare($dialect)->sql];

        yield 'a value that is projected' => ["SELECT {$cast} FROM `users` AS `u`", static fn (Dialect $dialect): string => $select(Expression::uuid(self::UUID))->toSql($dialect)];

        yield 'a value that is projected under an alias' => ["SELECT {$cast} AS `v` FROM `users` AS `u`", static fn (Dialect $dialect): string => $select(Expression::uuid(self::UUID)->as('v'))->toSql($dialect)];

        yield 'an alias where none is written' => ["SELECT * FROM `users` WHERE (`id` = {$cast})", static fn (Dialect $dialect): string => self::byId(Expression::uuid(self::UUID)->as('v'))->toSql($dialect)];

        yield 'a column that is read' => ['SELECT `u`.`id` FROM `users` AS `u`', static fn (Dialect $dialect): string => $select(Expression::uuidColumn('u.id'))->toSql($dialect)];

        yield 'a column that is read under an alias' => ['SELECT `u`.`id` AS `user_id` FROM `users` AS `u`', static fn (Dialect $dialect): string => $select(Expression::uuidColumn('u.id', 'user_id'))->toSql($dialect)];

        yield 'a row that is written and returned' => [
            "INSERT INTO `users` (`id`) VALUES ({$cast}) RETURNING `id`",
            static fn (Dialect $dialect): string => Insert::create()->into('users')->columns('id')->values(Expression::uuid(self::UUID))->returning(Expression::uuidColumn('id'))->toSql($dialect),
        ];

        yield 'a default' => ["`id` UUID NULL DEFAULT {$cast}", static fn (Dialect $dialect): string => ColumnDefinition::create('id', DataType::Uuid)->default(Expression::uuid(self::UUID))->toSql($dialect)];
    }

    public function testAnAliasFollowsTheMariaDbWrappers(): void
    {
        $this->assertSame("UNHEX(REPLACE('" . self::UUID . "', '-', '')) AS `u`", new UuidInput(new Value(self::UUID))->as('u')->toSql(new MariaDbDialect()));
        $this->assertSame(self::decoded('`id`') . ' AS `u`', new UuidOutput(new ColumnReference('id'))->as('u')->toSql(new MariaDbDialect()));
    }

    public function testAnAliasFollowsThePostgresCast(): void
    {
        $this->assertSame("'a'::uuid AS \"u\"", new UuidInput(new Value('a'))->as('u')->toSql(new PostgresDialect()));
    }

    /**
     * The ways a value reaches a statement through `Expr::uuid()`: each gives the SQL that holds it, or
     * the values bound.
     *
     * @return array<string, callable(mixed): mixed>
     */
    private static function waysIn(Dialect $dialect): array
    {
        return [
            'inline' => static fn (mixed $value): string => self::byId(Expression::uuid(Expression::val($value)))->toSql($dialect),
            'prepared' => static fn (mixed $value): array => self::byId(Expression::uuid(Expression::val($value)))->prepare($dialect)->parameters,
            'under a key' => static fn (mixed $value): array => self::byId(Expression::uuid(Expression::param('id', $value)))->prepare($dialect)->parameters,
            'bound again' => static fn (mixed $value): array => self::byId(Expression::uuid(Expression::param('id')))->prepare($dialect)->bind('id', $value)->parameters,
        ];
    }

    private static function byId(ExpressionInterface $id): Select
    {
        return Select::create()->from('users')->where(Expression::eq('id', $id));
    }

    /** An object whose text is the one given, as the UUID of a library is. */
    private static function written(string $text): Stringable
    {
        return new class($text) implements Stringable {
            public function __construct(private readonly string $text) {}

            public function __toString(): string
            {
                return $this->text;
            }
        };
    }

    /** The MariaDB decoding of a UUID, around the SQL that reads it. */
    private static function decoded(string $sql): string
    {
        return "LOWER(INSERT(INSERT(INSERT(INSERT(HEX({$sql}), 9, 0, '-'), 14, 0, '-'), 19, 0, '-'), 24, 0, '-'))";
    }
}
