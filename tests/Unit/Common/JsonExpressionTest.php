<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Expression\Json;
use Rak200\SqlBuilder\Common\Expression\JsonContains;
use Rak200\SqlBuilder\Common\Expression\JsonHasKey;
use Rak200\SqlBuilder\Common\Expression\JsonLength;
use Rak200\SqlBuilder\Common\Expression\JsonText;
use Rak200\SqlBuilder\Common\Expression\Value;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnReference;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonContainsExpressionRenderer as MariaDbJsonContainsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonExpressionRenderer as MariaDbJsonExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonLengthExpressionRenderer as MariaDbJsonLengthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\MariaDb\Renderer\JsonTextExpressionRenderer as MariaDbJsonTextExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonContainsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonHasKeyExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonLengthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Renderer\Common\JsonTextExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\JsonContainsExpressionRenderer as SqliteJsonContainsExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\JsonExpressionRenderer as SqliteJsonExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\JsonLengthExpressionRenderer as SqliteJsonLengthExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\Renderer\JsonTextExpressionRenderer as SqliteJsonTextExpressionRenderer;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;
use Rak200\SqlBuilder\Dialect\UnsupportedFeatureException;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Prepared\Binder;

/**
 * A JSON document read at a path, as text, tested for a key, searched for a scalar and counted
 * (#81): PostgreSQL reads `jsonb` through a cast, MariaDB extracts with `JSON_EXTRACT()`, and SQLite
 * with `->`, searching an array with `json_each()`.
 *
 * @internal
 */
#[CoversClass(Expr::class)]
#[CoversClass(Json::class)]
#[CoversClass(JsonText::class)]
#[CoversClass(JsonHasKey::class)]
#[CoversClass(JsonContains::class)]
#[CoversClass(JsonLength::class)]
#[CoversClass(JsonExpressionRenderer::class)]
#[CoversClass(JsonTextExpressionRenderer::class)]
#[CoversClass(JsonHasKeyExpressionRenderer::class)]
#[CoversClass(JsonContainsExpressionRenderer::class)]
#[CoversClass(JsonLengthExpressionRenderer::class)]
#[CoversClass(MariaDbJsonExpressionRenderer::class)]
#[CoversClass(MariaDbJsonTextExpressionRenderer::class)]
#[CoversClass(MariaDbJsonContainsExpressionRenderer::class)]
#[CoversClass(MariaDbJsonLengthExpressionRenderer::class)]
#[CoversClass(SqliteJsonExpressionRenderer::class)]
#[CoversClass(SqliteJsonTextExpressionRenderer::class)]
#[CoversClass(SqliteJsonContainsExpressionRenderer::class)]
#[CoversClass(SqliteJsonLengthExpressionRenderer::class)]
#[CoversClass(MariaDbDialect::class)]
#[CoversClass(SqliteDialect::class)]
final class JsonExpressionTest extends TestCase
{
    /** The document, a path of keys, a path ending in an index read as text, the document as text, a key, a count and a search. */
    #[DataProvider('spellings')]
    public function testEachDialectReadsTheDocumentAsItsEngineDoes(Dialect $dialect, string $document, string $path, string $text, string $whole, string $key, string $length, string $contains): void
    {
        $data = Expr::json('data');

        $this->assertSame(
            [$document, $path, $text, $whole, $key, $length, $contains],
            array_map(static fn (ExpressionInterface $json): string => $dialect->renderExpression($json), [
                $data,
                $data->path('address', 'city'),
                $data->path('tags', 0)->text(),
                $data->text(),
                $data->path('address')->hasKey('zip'),
                Expr::jsonLength($data->path('tags')),
                Expr::jsonContains($data->path('tags'), 'php'),
            ])
        );
    }

    /** @return iterable<string, array{Dialect, string, string, string, string, string, string, string}> */
    public static function spellings(): iterable
    {
        yield 'default' => [
            new DefaultDialect(),
            'CAST(`data` AS JSONB)',
            "(CAST(`data` AS JSONB) -> 'address' -> 'city')",
            "(CAST(`data` AS JSONB) -> 'tags' ->> 0)",
            "(CAST(`data` AS JSONB) #>> '{}')",
            "((CAST(`data` AS JSONB) -> 'address' -> 'zip') IS NOT NULL)",
            "CASE WHEN jsonb_typeof((CAST(`data` AS JSONB) -> 'tags')) = 'array' THEN jsonb_array_length((CAST(`data` AS JSONB) -> 'tags')) END",
            "((CAST(`data` AS JSONB) -> 'tags') @> CAST('\"php\"' AS JSONB))",
        ];

        yield 'MariaDB' => [
            new MariaDbDialect(),
            '`data`',
            "JSON_EXTRACT(`data`, '$.\"address\".\"city\"')",
            "CASE JSON_TYPE(JSON_EXTRACT(`data`, '$.\"tags\"[0]')) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(JSON_EXTRACT(`data`, '$.\"tags\"[0]')) END",
            "CASE JSON_TYPE(`data`) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(`data`) END",
            "(JSON_EXTRACT(`data`, '$.\"address\".\"zip\"') IS NOT NULL)",
            "CASE WHEN JSON_TYPE(JSON_EXTRACT(`data`, '$.\"tags\"')) = 'ARRAY' THEN JSON_LENGTH(JSON_EXTRACT(`data`, '$.\"tags\"')) END",
            "JSON_CONTAINS(JSON_EXTRACT(`data`, '$.\"tags\"'), '\"php\"')",
        ];

        yield 'PostgreSQL' => [
            new PostgresDialect(),
            'CAST("data" AS JSONB)',
            "(CAST(\"data\" AS JSONB) -> 'address' -> 'city')",
            "(CAST(\"data\" AS JSONB) -> 'tags' ->> 0)",
            "(CAST(\"data\" AS JSONB) #>> '{}')",
            "((CAST(\"data\" AS JSONB) -> 'address' -> 'zip') IS NOT NULL)",
            "CASE WHEN jsonb_typeof((CAST(\"data\" AS JSONB) -> 'tags')) = 'array' THEN jsonb_array_length((CAST(\"data\" AS JSONB) -> 'tags')) END",
            "((CAST(\"data\" AS JSONB) -> 'tags') @> CAST('\"php\"' AS JSONB))",
        ];

        yield 'SQLite' => [
            new SqliteDialect(),
            '`data`',
            "(`data` -> '$.\"address\".\"city\"')",
            "CASE json_type((`data` -> '$.\"tags\"[0]')) WHEN 'text' THEN (`data` -> '$.\"tags\"[0]') ->> '$' WHEN 'null' THEN NULL ELSE (`data` -> '$.\"tags\"[0]') END",
            "CASE json_type(`data`) WHEN 'text' THEN `data` ->> '$' WHEN 'null' THEN NULL ELSE `data` END",
            "((`data` -> '$.\"address\".\"zip\"') IS NOT NULL)",
            "CASE WHEN json_type((`data` -> '$.\"tags\"')) = 'array' THEN json_array_length((`data` -> '$.\"tags\"')) END",
            "CASE WHEN json_type((`data` -> '$.\"tags\"')) IS NULL THEN NULL ELSE EXISTS (SELECT 1 FROM json_each((`data` -> '$.\"tags\"')) WHERE typeof(`key`) <> 'text' AND `type` = 'text' AND `value` = 'php') END",
        ];
    }

    /** Each step returns a new expression, so one document can be read at several paths. */
    public function testAPathLeavesTheExpressionItWasTakenFromAsItIs(): void
    {
        $data = Expr::json('data');
        $address = $data->path('address');
        $city = $address->path('city', 'name', 0);

        $this->assertSame([], $data->path);
        $this->assertSame(['address'], $address->path);
        $this->assertSame(['address', 'city', 'name', 0], $city->path);
        $this->assertSame(['address', 'zip'], $address->hasKey('zip')->json->path);
        $this->assertSame($address, $address->text()->json);
        $this->assertEquals(new ColumnReference('data'), $city->document);
    }

    /**
     * A step given by name, as an associative array spreads its values, is a step like any other,
     * and the path stays a list.
     */
    public function testAStepGivenByNameIsAStepAndThePathStaysAList(): void
    {
        $steps = Expr::json('data')->path('address', ...['street' => 'lines', 'first' => 0]);

        $this->assertSame(['address', 'lines', 0], $steps->path);
        $this->assertSame('(CAST("data" AS JSONB) -> \'address\' -> \'lines\' -> 0)', new PostgresDialect()->renderExpression($steps));
    }

    /** A document is a column named by a string or any expression; a {@see Json} is taken as it is. */
    public function testADocumentIsAColumnAnExpressionOrAJsonTakenAsItIs(): void
    {
        $address = Expr::json('data')->path('address');

        $this->assertSame($address, Expr::json($address));
        $this->assertSame($address, Expr::jsonLength($address)->json);
        $this->assertSame($address, Expr::jsonContains($address, 1)->json);
        $this->assertSame([], Expr::jsonLength('tags')->json->path);
        $this->assertSame(
            '(CAST(? AS JSONB) ->> \'a\')',
            new PostgresDialect()->withBinder($binder = new Binder())->renderExpression(Expr::json(Expr::val('{"a": 1}'))->path('a')->text())
        );
        $this->assertSame(['{"a": 1}'], $binder->values());
    }

    /** A string reads a key, a number in it included, and an integer an element. */
    public function testAStringIsAKeyAndAnIntegerAnIndex(): void
    {
        $steps = Expr::json('data')->path('0', 0, '-1');

        $this->assertSame("(CAST(\"data\" AS JSONB) -> '0' -> 0 -> '-1')", new PostgresDialect()->renderExpression($steps));
        $this->assertSame("JSON_EXTRACT(`data`, '$.\"0\"[0].\"-1\"')", new MariaDbDialect()->renderExpression($steps));
        $this->assertSame('$."0"[0]."-1"', $steps->jsonPath());
    }

    /** An index counts from 0, wherever the step is given. */
    public function testAnIndexBelowZeroIsRefused(): void
    {
        $data = Expr::json('data');

        $this->assertSame([0], $data->path(0)->path);
        foreach ([static fn (): Json => $data->path(-1), static fn (): JsonHasKey => $data->hasKey(-1), static fn (): Json => new Json('data', ['a', -2])] as $refused) {
            try {
                $refused();
                $this->fail('A negative index was taken.');
            } catch (InvalidArgumentException $e) {
                $this->assertMatchesRegularExpression('/^A JSON index counts from 0, so -[12] reads no element\.$/', $e->getMessage());
            }
        }
    }

    /** A key must be text JSON can hold, as every engine reads the path as UTF-8. */
    public function testAKeyThatIsNotValidUtf8IsRefused(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('A JSON key must be valid UTF-8.'));

        Expr::json('data')->path('a', "\xFF");
    }

    /**
     * A key is written as a JSON string, with nothing escaped that need not be, as MariaDB and SQLite
     * 3.40 find a key only as the document spells it. A quote or a backslash is escaped in the path,
     * and the path again where it is a literal.
     */
    public function testAKeyIsWrittenAsAJsonStringThatEscapesOnlyWhatItMust(): void
    {
        $keys = Expr::json('data')->path('é/ü', "it's", 'a\b', 'say "hi"');

        $this->assertSame('$."é/ü"."it\'s"."a\\\b"."say \"hi\""', $keys->jsonPath());
        $this->assertSame(
            'JSON_EXTRACT(`data`, \'$."é/ü"."it\'\'s"."a\\\\\\\b"."say \\\"hi\\\""\')',
            new MariaDbDialect()->renderExpression($keys)
        );
        $this->assertSame(
            '(CAST("data" AS JSONB) -> \'é/ü\' -> \'it\'\'s\' -> \'a\b\' -> \'say "hi"\')',
            new PostgresDialect()->renderExpression($keys)
        );
    }

    /**
     * SQLite 3.46 and earlier find no key that holds a double quote, however the path writes it, so
     * the dialect refuses one wherever the path is read.
     */
    public function testSqliteRefusesAKeyThatHoldsADoubleQuote(): void
    {
        $quoted = Expr::json('data')->path('say "hi"');
        $dialect = new SqliteDialect();

        $this->assertSame("(`data` -> '$.\"it''s\"[0]')", $dialect->renderExpression(Expr::json('data')->path("it's", 0)));
        foreach ([$quoted, $quoted->text(), Expr::json('data')->hasKey('say "hi"'), Expr::jsonLength($quoted), Expr::jsonContains($quoted, 1)] as $refused) {
            try {
                $dialect->renderExpression($refused);
                $this->fail('A key with a double quote was rendered.');
            } catch (UnsupportedFeatureException $e) {
                $this->assertSame('SQLite 3.46 and earlier find no JSON key that holds a double quote, so the SQLite dialect refuses one.', $e->getMessage());
            }
        }
    }

    /**
     * The scalar is given as JSON text, with nothing escaped that need not be and a float keeping its
     * decimal point, and binds like any other value. SQLite compares each element's own value, typed.
     */
    #[DataProvider('scalars')]
    public function testTheScalarSearchedForIsJsonTextThatBinds(bool|float|int|string|null $scalar, string $json, string $sqlite, mixed $bound): void
    {
        $contains = Expr::jsonContains('tags', $scalar);

        $this->assertSame($json, $contains->jsonValue());
        $this->assertSame('(CAST("tags" AS JSONB) @> CAST(? AS JSONB))', new PostgresDialect()->withBinder($binder = new Binder())->renderExpression($contains));
        $this->assertSame([$json], $binder->values());
        $this->assertSame('JSON_CONTAINS(`tags`, ?)', new MariaDbDialect()->withBinder($binder = new Binder())->renderExpression($contains));
        $this->assertSame([$json], $binder->values());
        $this->assertSame(
            "CASE WHEN json_type(`tags`) IS NULL THEN NULL ELSE EXISTS (SELECT 1 FROM json_each(`tags`) WHERE typeof(`key`) <> 'text' AND {$sqlite}) END",
            new SqliteDialect()->withBinder($binder = new Binder())->renderExpression($contains)
        );
        $this->assertSame($bound, $binder->values());
    }

    /** @return iterable<string, array{null|bool|float|int|string, string, string, list<mixed>}> */
    public static function scalars(): iterable
    {
        yield 'a string' => ['é/ü', '"é/ü"', "`type` = 'text' AND `value` = ?", ['é/ü']];

        yield 'an integer' => [1, '1', "`type` IN ('integer', 'real') AND `value` = CAST(? AS INTEGER)", [1]];

        yield 'a float' => [1.0, '1.0', "`type` IN ('integer', 'real') AND `value` = CAST(? AS REAL)", [1.0]];

        yield 'true' => [true, 'true', "`type` = 'true'", []];

        yield 'false' => [false, 'false', "`type` = 'false'", []];

        yield 'null' => [null, 'null', "`type` = 'null'", []];
    }

    /**
     * A dialect that writes the document more than once renders it once for each place, so a value
     * in it binds once for each placeholder, in the order the placeholders are written.
     *
     * @param list<int|string> $searched
     */
    #[DataProvider('repeated')]
    public function testADocumentWrittenMoreThanOnceBindsOnceForEachPlace(Dialect $dialect, string $text, string $length, string $contains, array $searched): void
    {
        $document = Expr::json(Expr::val('[1]'));
        $render = static function (ExpressionInterface $json) use ($dialect): array {
            $sql = $dialect->withBinder($binder = new Binder())->renderExpression($json);

            return [$sql, $binder->values()];
        };

        [$textSql, $textValues] = $render($document->text());
        [$lengthSql, $lengthValues] = $render(Expr::jsonLength($document));
        [$containsSql, $containsValues] = $render(Expr::jsonContains($document, 2));

        $this->assertSame([$text, $length, $contains], [$textSql, $lengthSql, $containsSql]);
        $this->assertSame(array_fill(0, substr_count($text, '?'), '[1]'), $textValues);
        $this->assertSame(['[1]', '[1]'], $lengthValues);
        $this->assertSame($searched, $containsValues);
    }

    /** @return iterable<string, array{Dialect, string, string, string, list<int|string>}> */
    public static function repeated(): iterable
    {
        yield 'MariaDB' => [
            new MariaDbDialect(),
            "CASE JSON_TYPE(?) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(?) END",
            "CASE WHEN JSON_TYPE(?) = 'ARRAY' THEN JSON_LENGTH(?) END",
            'JSON_CONTAINS(?, ?)',
            ['[1]', '2'],
        ];

        yield 'PostgreSQL' => [
            new PostgresDialect(),
            "(CAST(? AS JSONB) #>> '{}')",
            "CASE WHEN jsonb_typeof(CAST(? AS JSONB)) = 'array' THEN jsonb_array_length(CAST(? AS JSONB)) END",
            '(CAST(? AS JSONB) @> CAST(? AS JSONB))',
            ['[1]', '2'],
        ];

        yield 'SQLite' => [
            new SqliteDialect(),
            "CASE json_type(?) WHEN 'text' THEN ? ->> '$' WHEN 'null' THEN NULL ELSE ? END",
            "CASE WHEN json_type(?) = 'array' THEN json_array_length(?) END",
            "CASE WHEN json_type(?) IS NULL THEN NULL ELSE EXISTS (SELECT 1 FROM json_each(?) WHERE typeof(`key`) <> 'text' AND `type` IN ('integer', 'real') AND `value` = CAST(? AS INTEGER)) END",
            ['[1]', '[1]', 2],
        ];
    }

    /** JSON holds neither a number that is not finite nor a string that is not UTF-8. */
    #[DataProvider('unencodable')]
    public function testAScalarJsonCannotHoldIsRefused(float|string $scalar, string $message): void
    {
        $this->expectExceptionObject(new InvalidArgumentException($message));

        Expr::jsonContains('tags', $scalar);
    }

    /** @return iterable<string, array{float|string, string}> */
    public static function unencodable(): iterable
    {
        yield 'infinity' => [INF, 'A JSON number must be finite.'];

        yield 'minus infinity' => [-INF, 'A JSON number must be finite.'];

        yield 'not a number' => [NAN, 'A JSON number must be finite.'];

        yield 'a string that is not UTF-8' => ["\xFF", 'A JSON string must be valid UTF-8.'];
    }

    /** Each is aliased where it is projected, and only there. */
    #[DataProvider('aliased')]
    public function testTheAliasIsWrittenWhereTheExpressionIsProjected(ExpressionInterface $aliased, ExpressionInterface $plain, string $sql): void
    {
        $this->assertSame($sql, Select::create()->select($aliased, $plain)->from('t')->where(Expr::isNotNull($aliased))->toSql(new MariaDbDialect()));
    }

    /** @return iterable<string, array{ExpressionInterface, ExpressionInterface, string}> */
    public static function aliased(): iterable
    {
        $data = static fn (): Json => Expr::json('data')->path('a');
        $a = "JSON_EXTRACT(`data`, '$.\"a\"')";

        yield 'the JSON' => [$data()->as('v'), $data(), "SELECT {$a} AS `v`, {$a} FROM `t` WHERE ({$a} IS NOT NULL)"];

        $text = "CASE JSON_TYPE({$a}) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE({$a}) END";

        yield 'the text' => [$data()->text()->as('v'), $data()->text(), "SELECT {$text} AS `v`, {$text} FROM `t` WHERE ({$text} IS NOT NULL)"];

        $key = "(JSON_EXTRACT(`data`, '$.\"a\".\"b\"') IS NOT NULL)";

        yield 'the key' => [$data()->hasKey('b')->as('v'), $data()->hasKey('b'), "SELECT {$key} AS `v`, {$key} FROM `t` WHERE ({$key} IS NOT NULL)"];

        $length = "CASE WHEN JSON_TYPE({$a}) = 'ARRAY' THEN JSON_LENGTH({$a}) END";

        yield 'the length' => [Expr::jsonLength($data())->as('v'), Expr::jsonLength($data()), "SELECT {$length} AS `v`, {$length} FROM `t` WHERE ({$length} IS NOT NULL)"];

        $contains = "JSON_CONTAINS({$a}, '1')";

        yield 'the search' => [Expr::jsonContains($data(), 1)->as('v'), Expr::jsonContains($data(), 1), "SELECT {$contains} AS `v`, {$contains} FROM `t` WHERE ({$contains} IS NOT NULL)"];
    }
}
