<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Common\Expression;

use Rak200\SqlBuilder\Common\Expr;

/**
 * Whether a JSON document has a value at a path, the key tested being the path's last step:
 * {@see Json::hasKey()}.
 *
 * A key whose value is a JSON `null` is there, and nothing is in a NULL document, which gives false
 * rather than NULL. Every dialect writes it as the JSON at the path, tested with `IS NOT NULL`.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class JsonHasKey extends Expr
{
    /** Test for a value at a document's path. */
    public function __construct(
        /** The document, and the path whose last step is the key tested. */
        public readonly Json $json
    ) {}
}
