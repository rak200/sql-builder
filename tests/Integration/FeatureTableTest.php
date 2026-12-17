<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Rak200\SqlBuilder\Dialect\DefaultDialect;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\Feature;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dialect\Sqlite\SqliteDialect;

/**
 * The feature table of the dialects page against each dialect's answers.
 *
 * Under each dialect, a row that names a `Feature` reads ❌ where the dialect supports it in no
 * version, ✅ where in every one, and ✅ *(from X)* where from version X; a row that names none reads
 * ✅ under every dialect. Every `Feature` has a row.
 *
 * @internal
 */
#[CoversNothing] // the dialects' answers are the unit suite's to cover; this holds the page to them
final class FeatureTableTest extends TestCase
{
    private const string PAGE = 'docs/dialects.md';

    public function testEachRowGivesEachDialectsAnswer(): void
    {
        $features = [];

        foreach (Feature::cases() as $feature) {
            $features[$feature->name] = $feature;
        }

        $named = [];

        foreach ($this->rows() as [$line, $label, $answers]) {
            preg_match_all('/`Feature::(\w+)`/', $label, $matches);

            foreach ($answers as [$dialect, $answer]) {
                $where = self::PAGE . ":{$line}, under " . $dialect::class;

                if ($matches[1] === []) {
                    $this->assertTrue($answer, "{$where}: a row that names no feature is one every dialect renders.");
                }

                foreach ($matches[1] as $name) {
                    $this->assertArrayHasKey($name, $features, "{$where}: there is no Feature::{$name}.");
                    $this->assertSame($dialect->supportedSince($features[$name]), $answer, $where);
                    $named[] = $name;
                }
            }
        }

        $this->assertSame([], array_values(array_diff(array_keys($features), $named)), 'Each of these features has no row.');
    }

    /**
     * The table's rows: the page line each is on, its first cell, and each dialect's answer.
     *
     * @return list<array{int, string, list<array{Dialect, bool|string}>}>
     */
    private function rows(): array
    {
        $lines = file(dirname(__DIR__, 2) . '/' . self::PAGE, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);
        $header = null;

        foreach ($lines as $index => $line) {
            if (str_starts_with($line, '| Feature | `DefaultDialect`')) {
                $header = $index;
            }
        }

        $this->assertIsInt($header, 'The page has no feature table.');
        $known = [
            '`DefaultDialect`' => new DefaultDialect(),
            '`PostgresDialect`' => new PostgresDialect(),
            '`MariaDbDialect`' => new MariaDbDialect(),
            '`SqliteDialect`' => new SqliteDialect(),
        ];
        $dialects = [];

        foreach (array_slice(self::cells($lines[$header]), 1) as $name) {
            $this->assertArrayHasKey($name, $known, self::PAGE . ':' . ($header + 1) . ": no dialect is named {$name}.");
            $dialects[] = $known[$name];
        }

        $rows = [];

        for ($index = $header + 2; str_starts_with($lines[$index] ?? '', '|'); ++$index) {
            $cells = self::cells($lines[$index]);
            $this->assertCount(count($dialects) + 1, $cells, self::PAGE . ':' . ($index + 1));
            $answers = [];

            foreach ($dialects as $column => $dialect) {
                $answers[] = [$dialect, $this->answer($cells[$column + 1], $index + 1)];
            }

            $rows[] = [$index + 1, $cells[0], $answers];
        }

        return $rows;
    }

    /**
     * A row's cells, trimmed.
     *
     * @return list<string>
     */
    private static function cells(string $line): array
    {
        return array_map(trim(...), explode('|', trim($line, " \t|")));
    }

    /** What a cell says of a dialect: true for every version, false for none, or the version it starts at. */
    private function answer(string $cell, int $line): bool|string
    {
        if (str_starts_with($cell, '❌')) {
            return false;
        }

        $this->assertStringStartsWith('✅', $cell, self::PAGE . ":{$line}: a cell is ✅ or ❌.");

        return preg_match('/\(from (\d+(?:\.\d+)*)\)/', $cell, $from) === 1 ? $from[1] : true;
    }
}
