<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Exceptions;

/**
 * A configured signing key cannot be read or is of an unsupported type. Its message names the key's index, never its material.
 */
final class InvalidSigningKeyException extends BarkerException {}
