<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\ExpressionInterface;
use Rak200\SqlBuilder\Common\Reference\Column as ColumnRef;

/**
 * SQL function call expression (e.g. COUNT(*), UPPER(name)).
 *
 * Class name `Func` instead of `Function` because PHP reserves the latter.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Func extends Expr
{
    use Filterable;

    /**
     * Uppercased function name.
     */
    public readonly string $name;

    /**
     * Normalised argument expressions.
     *
     * @var ExpressionInterface[]
     */
    public readonly array $arguments;

    /**
     * Call a SQL function by name, normalising each argument to an expression.
     *
     * @param literal-string $name         function name (will be uppercased), which the analyser holds to
     *                                     text written in the code
     * @param mixed          ...$arguments Arguments — `ExpressionInterface` instances pass through,
     *                                     strings become column references, other scalars become literal values.
     */
    public function __construct(string $name, mixed ...$arguments)
    {
        $this->name = strtoupper($name);
        $this->arguments = array_map(
            static function (mixed $argument): ExpressionInterface {
                if ($argument instanceof ExpressionInterface) {
                    return $argument;
                }
                if (is_string($argument)) {
                    return new ColumnRef($argument);
                }

                return new Value($argument);
            },
            $arguments
        );
    }
}
