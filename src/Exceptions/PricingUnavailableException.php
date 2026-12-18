<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Exceptions;

/**
 * The price provider could not price the items, so the catalog fails closed (503 pricing_unavailable) instead of falling back to public prices.
 */
final class PricingUnavailableException extends BarkerException {}
