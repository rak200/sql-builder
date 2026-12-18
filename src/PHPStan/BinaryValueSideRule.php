<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\VerbosityLevel;
use Rak200\SqlBuilder\Common\Expr;

/**
 * Reports a string on the value side of `Expr::binary()` that may not be text written in the code.
 *
 * `Expr::binary()` reads a plain string on either side as a column, so request data on its value
 * side names a column instead of carrying a value: `Expr::binary('email', Binary::Eq, $input)`
 * compares `email` with whatever column `$input` names, `email` itself included, which matches
 * every row where it is set. A value predicate such as `Expr::eq()` reads its second argument as a
 * value, always, and `Expr::ref()` names a column on purpose.
 *
 * A `literal-string` is text written in the code, so it passes, as does anything that cannot be a
 * string. A `mixed`, which request data usually is, may be one, and is reported.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 *
 * @implements Rule<StaticCall>
 */
final class BinaryValueSideRule implements Rule
{
    /** The identifier its reports carry, which is the name a suppression gives. */
    public const string IDENTIFIER = 'sqlBuilder.binaryValueSide';

    /** The call it reads: a static one, of which `Expr::binary()` is the one it grades. */
    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    /** One report where the value side of `Expr::binary()` may be a string not written in the code. */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->class instanceof Name || !$node->name instanceof Identifier) {
            return [];
        }

        // The method the call reaches, through `self`, `static`, an alias or a subclass alike.
        $method = $scope->getMethodReflection($scope->resolveTypeByName($node->class), $node->name->name);

        if ($method === null || $method->getDeclaringClass()->getName() !== Expr::class || $method->getName() !== 'binary') {
            return [];
        }

        // Named arguments come back in the order of the parameters, so the third is `$right`.
        $acceptor = ParametersAcceptorSelector::selectFromArgs($scope, $node->getArgs(), $method->getVariants());
        $right = ArgumentsNormalizer::reorderArgs($acceptor, $node->getArgs())[2] ?? null;

        if ($right === null) {
            return [];
        }

        $type = $scope->getType($right->value);

        if ($type->isString()->no() || $type->isLiteralString()->yes()) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Expr::binary() reads a string on its value side as a column, and the %s given there may be one not written in the code.',
                $type->describe(VerbosityLevel::typeOnly()),
            ))
                ->identifier(self::IDENTIFIER)
                ->tip('Pass a value to a value predicate, such as Expr::eq(), which binds it, and name a column with Expr::ref().')
                ->build(),
        ];
    }
}
