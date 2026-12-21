<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Exceptions;

/**
 * A product extension wrote a metadata key outside the extension namespace.
 */
final class InvalidExtensionException extends BarkerException {}
