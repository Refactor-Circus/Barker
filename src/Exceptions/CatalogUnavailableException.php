<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Exceptions;

/**
 * The catalog source failed, so the catalog answers 503 catalog_unavailable.
 */
final class CatalogUnavailableException extends BarkerException {}
