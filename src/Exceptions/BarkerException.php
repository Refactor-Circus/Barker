<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Exceptions;

use RefactorCircus\Keystone\Exceptions\PackageException;

/**
 * Every exception Barker throws: catch it for anything from the package, or
 * a subclass for one condition. On the protocol surface `barker.http` turns
 * them into the UCP error envelope, so no message reaches an agent unless it
 * was written for one (`ProtocolErrorException`).
 */
abstract class BarkerException extends PackageException {}
