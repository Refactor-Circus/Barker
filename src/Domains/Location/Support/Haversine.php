<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Location\Support;

/**
 * Great-circle distance on a sphere of the mean Earth radius, in metres.
 */
final class Haversine
{
    public const float EARTH_RADIUS_M = 6_371_000.0;

    /**
     * The unrounded distance in metres between two WGS 84 points in decimal
     * degrees.
     */
    public static function distance(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
    {
        $phiA = deg2rad($latitudeA);
        $phiB = deg2rad($latitudeB);
        $deltaPhi = deg2rad($latitudeB - $latitudeA);
        $deltaLambda = deg2rad($longitudeB - $longitudeA);

        $a = sin($deltaPhi / 2) ** 2 + cos($phiA) * cos($phiB) * sin($deltaLambda / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($a)));
    }
}
