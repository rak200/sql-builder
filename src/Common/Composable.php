<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common;

use LogicException;

/**
 * Building a statement in steps decided at run time, without breaking the chain: `when()` and
 * `unless()` run a step only where a condition says so, and `tap()` runs one given from elsewhere.
 *
 * Each step is a callback that gets the builder and builds on it. A builder changes in place, so
 * what a callback returns is not used: it returns the builder it was given, as every builder method
 * does, or nothing. Anything else is refused, because a copy or a new builder it returned would be
 * lost, and the step with it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
trait Composable
{
    /**
     * Run a step when a condition holds, and another, if given, when it does not.
     *
     * The condition is a `bool`, so that what PHP reads as false, such as `'0'`, is not taken for
     * one by accident.
     *
     * @param callable(static): mixed      $then      the step to run when the condition holds
     * @param null|callable(static): mixed $otherwise the step to run when it does not
     *
     * @throws LogicException when the step run returns anything but this builder or nothing
     */
    public function when(bool $condition, callable $then, ?callable $otherwise = null): static
    {
        $step = $condition ? $then : $otherwise;

        return $step === null ? $this : $this->runStep($step, 'when');
    }

    /**
     * Run a step when a condition does not hold, and another, if given, when it does.
     *
     * @param callable(static): mixed      $then      the step to run when the condition does not hold
     * @param null|callable(static): mixed $otherwise the step to run when it does
     *
     * @throws LogicException when the step run returns anything but this builder or nothing
     */
    public function unless(bool $condition, callable $then, ?callable $otherwise = null): static
    {
        $step = $condition ? $otherwise : $then;

        return $step === null ? $this : $this->runStep($step, 'unless');
    }

    /**
     * Run a step on this builder, such as a filter the application applies to many statements.
     *
     * @param callable(static): mixed $step the step to run
     *
     * @throws LogicException when the step returns anything but this builder or nothing
     */
    public function tap(callable $step): static
    {
        return $this->runStep($step, 'tap');
    }

    /**
     * Run a step on this builder, and refuse what it returns unless that is this builder or nothing.
     *
     * @param callable(static): mixed $step   the step to run
     * @param string                  $method the method the step was given to, for the refusal
     */
    private function runStep(callable $step, string $method): static
    {
        $returned = $step($this);

        if ($returned !== null && $returned !== $this) {
            throw new LogicException(sprintf(
                'The step given to %s() returned %s, which is not the builder it was given: a step builds on that builder and returns it or nothing, as a copy or a new builder it returned would be lost.',
                $method,
                get_debug_type($returned),
            ));
        }

        return $this;
    }
}
