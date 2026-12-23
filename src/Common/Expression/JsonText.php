<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;

/**
 * The value at a path in a JSON document, as text: {@see Json::text()}.
 *
 * A string is itself, a number is as the document writes it, `true` and `false` are those words, and
 * an object or an array is its JSON text, spaced as each engine spaces it. A JSON `null`, like a path
 * that finds nothing, is NULL. Compare a number through {@see Expr::cast()}, as SQLite would compare
 * the text `1.50` with the number 1.5 as two values of different types.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class JsonText extends Expr
{
    /** Read the value at a document's path as text. */
    public function __construct(
        /** The document and the path the value is read at. */
        public readonly Json $json
    ) {}
}
