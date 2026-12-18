<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Rak200\SqlBuilder\PHPStan\BinaryValueSideRule;

/**
 * The rule that reports a string on the value side of `Expr::binary()` that may not be text written
 * in the code (#85).
 *
 * @internal
 *
 * @extends RuleTestCase<BinaryValueSideRule>
 */
#[CoversClass(BinaryValueSideRule::class)]
final class BinaryValueSideRuleTest extends RuleTestCase
{
    /**
     * The file a case is analysed in: the snippet lands on {@see self::LINE}, inside a function
     * whose parameters give it a value of every type to pass, beside a class with a `binary()` of
     * its own.
     *
     * It is written per case rather than kept in the tree, because this repository's analysis runs
     * the rule too, and a file of deliberate violations under `tests/` is one it would grade.
     */
    private const string FIXTURE = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Rak200\SqlBuilder\Tests\Unit\PHPStan;

        use Rak200\SqlBuilder\Common\Enum\Operator\Binary;
        use Rak200\SqlBuilder\Common\Expr;
        use Rak200\SqlBuilder\Common\Expression\Raw;
        use Rak200\SqlBuilder\Common\ExpressionInterface;

        /**
         * @param literal-string $literal
         * @param array<mixed>   $parts
         */
        function fixture(string $input, string $literal, mixed $anything, int $number, ExpressionInterface $expression, array $parts, string $method): void
        {
            %s
        }

        final class Other
        {
            public static function binary(mixed $left, Binary $operator, mixed $right): void {}
        }
        PHP;

    private const int LINE = 18;

    private const string MESSAGE = 'Expr::binary() reads a string on its value side as a column, and the %s given there may be one not written in the code.';

    private string $file = '';

    protected function tearDown(): void
    {
        if ($this->file !== '') {
            unlink($this->file);
        }

        parent::tearDown();
    }

    /** A string that may hold request data is reported where it reaches the value side. */
    #[DataProvider('reported')]
    public function testAValueSideThatMayBeAnyStringIsReported(string $snippet, string $type): void
    {
        $this->analyse([$this->fixture($snippet)], [
            [sprintf(self::MESSAGE, $type), self::LINE, 'Pass a value to a value predicate, such as Expr::eq(), which binds it, and name a column with Expr::ref().'],
        ]);
    }

    /**
     * Each call the rule reports, and the type its message names.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function reported(): iterable
    {
        yield 'a string' => ['Expr::binary(\'email\', Binary::Eq, $input);', 'string'];

        yield 'anything at all' => ['Expr::binary(\'email\', Binary::Eq, $anything);', 'mixed'];

        yield 'request data with a default' => ['Expr::binary(\'email\', Binary::Eq, $_GET[\'email\'] ?? \'email\');', 'mixed'];

        yield 'a named argument' => ['Expr::binary(right: $input, operator: Binary::Eq, left: \'email\');', 'string'];

        yield 'through a subclass' => ['Raw::binary(\'email\', Binary::Eq, $input);', 'string'];

        yield 'in another case' => ['Expr::BINARY(\'email\', Binary::Eq, $input);', 'string'];
    }

    /** What cannot be a string not written in the code, and every other call, is left alone. */
    #[DataProvider('passed')]
    public function testEverythingElseIsLeftAlone(string $snippet): void
    {
        $this->analyse([$this->fixture($snippet)], []);
    }

    /**
     * Each call the rule leaves alone.
     *
     * @return iterable<string, array{string}>
     */
    public static function passed(): iterable
    {
        yield 'a literal string' => ['Expr::binary(\'email\', Binary::Eq, $literal);'];

        yield 'a string written in the call' => ['Expr::binary(\'email\', Binary::Eq, \'email\');'];

        yield 'a number' => ['Expr::binary(\'id\', Binary::Eq, $number);'];

        yield 'an expression' => ['Expr::binary(\'id\', Binary::Eq, $expression);'];

        yield 'a string on the column side' => ['Expr::binary($input, Binary::Eq, 1);'];

        yield 'arguments unpacked' => ['Expr::binary(...$parts);'];

        yield 'a value predicate' => ['Expr::eq(\'email\', $input);'];

        yield 'another of its methods with three arguments' => ['Expr::between(\'name\', \'a\', $input);'];

        yield 'another class\'s binary()' => ['Other::binary(\'email\', Binary::Eq, $input);'];

        yield 'a method that does not exist' => ['Expr::nope(\'email\', Binary::Eq, $input);'];

        yield 'a method named at run time' => ['Expr::$method(\'email\', Binary::Eq, $input);'];

        yield 'a class named at run time' => ['$class = Expr::class; $class::binary(\'email\', Binary::Eq, $input);'];
    }

    protected function getRule(): Rule
    {
        return new BinaryValueSideRule();
    }

    private function fixture(string $snippet): string
    {
        $this->file = sys_get_temp_dir() . '/sql-builder-binary-value-side-' . bin2hex(random_bytes(8)) . '.php';
        file_put_contents($this->file, sprintf(self::FIXTURE, $snippet));

        return $this->file;
    }
}
