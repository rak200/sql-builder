<?php

declare(strict_types=1);

namespace Rak200\SqlBuilder\Dialect;

use RuntimeException;

/**
 * Thrown when a dialect is asked to render a feature it does not support
 * (e.g. PostgreSQL receiving an `ON DUPLICATE KEY UPDATE` clause).
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class UnsupportedFeatureException extends RuntimeException
{
    /**
     * The refusal of a feature the engine has from a later version than the dialect renders for,
     * which names both versions.
     *
     * @param Dialect $dialect the dialect that refuses the feature
     * @param Feature $feature the feature, whose first version the dialect's table gives
     * @param string  $engine  the engine, as the message names it, such as `MariaDB`
     * @param string  $what    the feature, as the message names it, such as `RETURNING on UPDATE`
     */
    public static function forVersion(Dialect $dialect, Feature $feature, string $engine, string $what): self
    {
        $since = $dialect->supportedSince($feature);

        return new self(match (true) {
            !is_string($since) => "{$engine} does not support {$what}.",
            $dialect->version === null => "{$engine} supports {$what} from {$since}, and this dialect has no version; give it the server's, or build it with Dialect::fromPdo().",
            default => "{$engine} supports {$what} from {$since}, and this dialect renders for {$dialect->version}.",
        });
    }
}
