<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Exceptions;

/**
 * A config key holds a value Barker cannot run with. Boot throws it, naming
 * the key, so a broken install fails fast instead of serving a
 * non-conformant surface.
 */
final class InvalidConfigurationException extends BarkerException
{
    /**
     * The full config key at fault, e.g. `barker.discovery.max_age`.
     */
    public private(set) string $key = '';

    public static function forKey(string $key, string $reason): self
    {
        $exception = new self(sprintf('Invalid Barker configuration [%s]: %s', $key, $reason));
        $exception->key = $key;

        return $exception;
    }
}
