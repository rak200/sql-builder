<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

/**
 * MariaDB 10.5+ UPDATE renderer.
 *
 * Refuses `RETURNING`, as {@see UpdateRenderer} does. The releases that `MariaDb105Dialect`
 * resolves to accept `RETURNING` on INSERT and DELETE, and reject it on UPDATE as a syntax error,
 * measured on 11.8. MariaDB 13.1 accepts it there, so re-enabling it belongs to a dialect for the
 * release that introduced it, not to this one.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UpdateRenderer105 extends UpdateRenderer {}
