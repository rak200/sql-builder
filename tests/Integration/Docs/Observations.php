<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Tests\Integration\Docs;

/**
 * The values a page's statements produced, held against what their output comments say.
 *
 * The page's script hands each value to {@see observe()}, under the number of its statement.
 *
 * @internal
 */
final class Observations
{
    /** @var list<string> */
    private array $failures = [];

    /** @var array<int, true> */
    private array $observed = [];

    /**
     * @param array<int, list<Expectation>> $expectations what each statement's output comment says,
     *                                                    by statement number
     */
    public function __construct(private readonly array $expectations) {}

    /** Hold one statement's value against its output comment, under each label it names. */
    public function observe(int $statement, mixed $value): void
    {
        $this->observed[$statement] = true;

        foreach ($this->expectations[$statement] ?? [] as $expectation) {
            foreach ($expectation->labels === [] ? [''] : $expectation->labels as $label) {
                $actual = Rendering::of($value, $label);

                if (!$expectation->matches($actual)) {
                    $this->failures[] = sprintf(
                        "%s%s\n  expected: %s\n  actual:   %s",
                        $expectation->location(),
                        $label === '' ? '' : ' (' . $label . ')',
                        $expectation->expected,
                        $actual,
                    );
                }
            }
        }
    }

    /**
     * Every output comment that disagrees with its statement.
     *
     * @return list<string>
     */
    public function mismatches(): array
    {
        return $this->failures;
    }

    /**
     * Every output comment whose statement never ran, although the page ran to its end.
     *
     * @return list<string>
     */
    public function unreached(): array
    {
        $unreached = [];

        foreach ($this->expectations as $statement => $expectations) {
            if (!isset($this->observed[$statement])) {
                foreach ($expectations as $expectation) {
                    $unreached[] = $expectation->location() . "\n  never reached";
                }
            }
        }

        return $unreached;
    }
}
