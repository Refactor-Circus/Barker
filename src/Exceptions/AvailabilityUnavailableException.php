<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Exceptions;

/**
 * The availability provider failed, so the catalog answers 503 availability_unavailable.
 */
final class AvailabilityUnavailableException extends BarkerException {}
