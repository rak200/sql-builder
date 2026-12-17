<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

/**
 * MariaDB 10.5+ UPDATE renderer, which is now its parent as it is.
 *
 * {@see UpdateRenderer} reads `RETURNING` from the dialect's version, from 13.0, so no renderer is
 * needed for a version.
 *
 * @deprecated use {@see UpdateRenderer}, which reads the dialect's version
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class UpdateRenderer105 extends UpdateRenderer {}
