<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Enums;

/**
 * A configured key's place in rotation: the `active` key signs, and both
 * are published so platforms can verify what either signed.
 */
enum KeyStatus: string
{
    case Active = 'active';
    case Retiring = 'retiring';
}
