<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\Common;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Common\Name;

/**
 * @internal
 */
#[CoversClass(Name::class)]
final class NameTest extends TestCase
{
    /** @param list<string> $parts */
    #[DataProvider('nameProvider')]
    public function testADotSeparatesThePartsOfANameUnlessItIsEscaped(string $name, array $parts, string $qualifier, string $unqualified): void
    {
        $this->assertSame($parts, Name::parts($name));
        $this->assertSame($qualifier, Name::qualifier($name));
        $this->assertSame($unqualified, Name::unqualified($name));
        $this->assertSame(count($parts) > 1, Name::isQualified($name));
    }

    /** @return array<string, array{string, list<string>, string, string}> */
    public static function nameProvider(): array
    {
        return [
            'one part' => ['user', ['user'], '', 'user'],
            'a schema and a table' => ['auth.user', ['auth', 'user'], 'auth', 'user'],
            'a schema, a table and a column' => ['auth.user.id', ['auth', 'user', 'id'], 'auth.user', 'id'],
            'a dot of the name' => ['user\.rule', ['user\.rule'], '', 'user\.rule'],
            'a dot of each part' => ['a\.b.c\.d.e\.f', ['a\.b', 'c\.d', 'e\.f'], 'a\.b.c\.d', 'e\.f'],
            'a backslash of the name, then a separator' => ['a\\\.b', ['a\\\\', 'b'], 'a\\\\', 'b'],
            'a backslash of the name, then a dot of it' => ['a\\\\\.b', ['a\\\\\.b'], '', 'a\\\\\.b'],
            'a backslash that escapes nothing' => ['App\User.id', ['App\User', 'id'], 'App\User', 'id'],
            'a backslash that ends the name' => ['t.a\\', ['t', 'a\\'], 't', 'a\\'],
            'a line break' => ["a\n.b", ["a\n", 'b'], "a\n", 'b'],
            'bytes that are no text' => ["\xFF.b", ["\xFF", 'b'], "\xFF", 'b'],
            'no text between two dots' => ['a..b', ['a', '', 'b'], 'a.', 'b'],
            'a dot at each end' => ['.a.', ['', 'a', ''], '.a', ''],
            'no text at all' => ['', [''], '', ''],
        ];
    }

    #[DataProvider('textProvider')]
    public function testAnEscapedTextIsOnePartThatStandsForIt(string $text, string $escaped): void
    {
        $this->assertSame($escaped, Name::escape($text));
        $this->assertSame([$escaped], Name::parts($escaped));
        $this->assertSame($text, Name::unescape($escaped));
    }

    /** @return array<string, array{string, string}> */
    public static function textProvider(): array
    {
        return [
            'nothing to escape' => ['user', 'user'],
            'a dot' => ['user.rule', 'user\.rule'],
            'two dots' => ['a..b', 'a\.\.b'],
            'a backslash that escapes nothing' => ['App\User', 'App\User'],
            'two backslashes' => ['a\\\b', 'a\\\\\b'],
            'a backslash before a dot' => ['a\.b', 'a\\\\\.b'],
            'a backslash at the end, where a separator may follow' => ['a\\', 'a\\\\'],
            'the characters that quote' => ['a`b"c\'d', 'a`b"c\'d'],
            'no text' => ['', ''],
        ];
    }

    public function testABackslashBeforeAnyOtherCharacterStandsForItself(): void
    {
        $this->assertSame('App\User', Name::unescape('App\User'));
        $this->assertSame('a\\', Name::unescape('a\\'));
        $this->assertSame('a\b.c', Name::unescape('a\\\b\.c'));
    }
}
