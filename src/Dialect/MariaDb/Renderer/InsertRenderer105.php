<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

/**
 * MariaDB 10.5+ INSERT renderer, which is now its parent as it is.
 *
 * {@see InsertRenderer} reads `RETURNING` from the dialect's version, from 10.5, so no renderer is
 * needed for that version.
 *
 * @deprecated use {@see InsertRenderer}, which reads the dialect's version
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class InsertRenderer105 extends InsertRenderer {}
