<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use RefactorCircus\Barker\Domains\Agent\Http\Middleware\Negotiate;
use RefactorCircus\Barker\Domains\Location\Http\Controllers\LocationController;

Route::post('locations/search', [LocationController::class, 'search'])
    ->name('locations.search')
    ->defaults(Negotiate::OPERATION, 'search_locations');

Route::post('locations/lookup', [LocationController::class, 'lookup'])
    ->name('locations.lookup')
    ->defaults(Negotiate::OPERATION, 'lookup_locations');
