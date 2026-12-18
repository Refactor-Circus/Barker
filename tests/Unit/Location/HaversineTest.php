<?php

declare(strict_types=1);

use RefactorCircus\Barker\Domains\Location\Support\Haversine;

it('measures great-circle distance on a 6,371 km sphere', function () {
    expect(Haversine::distance(0.0, 0.0, 0.0, 0.0))->toBe(0.0)
        ->and(Haversine::distance(0.0, 0.0, 0.0, 1.0))->toEqualWithDelta(6_371_000 * M_PI / 180, 0.0001)
        ->and(Haversine::distance(0.0, 0.0, 0.0, 180.0))->toEqualWithDelta(6_371_000 * M_PI, 0.001)
        ->and(Haversine::distance(51.5007, -0.1246, 40.6892, -74.0445))->toEqualWithDelta(5_574_840, 1_000);
});

it('takes the short way across the antimeridian', function () {
    expect(Haversine::distance(0.0, 179.5, 0.0, -179.5))->toEqualWithDelta(6_371_000 * M_PI / 180, 0.0001);
});
