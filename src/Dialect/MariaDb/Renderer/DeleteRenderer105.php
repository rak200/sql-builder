<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect\MariaDb\Renderer;

/**
 * MariaDB 10.5+ DELETE renderer, which is now its parent as it is.
 *
 * {@see DeleteRenderer} reads from the dialect's version `RETURNING`, from 10.0.5, an alias on the
 * table, from 11.6, and `ORDER BY` and `LIMIT` on a multi-table DELETE, from 11.8, so no renderer is
 * needed for a version.
 *
 * @deprecated use {@see DeleteRenderer}, which reads the dialect's version
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
class DeleteRenderer105 extends DeleteRenderer {}
