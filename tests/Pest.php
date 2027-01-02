<?php

declare(strict_types=1);

use RefactorCircus\Barker\Tests\IntegrationTestCase;
use RefactorCircus\Barker\Tests\PennantTestCase;
use RefactorCircus\Barker\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit', 'Conformance');
// The same application with Laravel Pennant installed.
uses(PennantTestCase::class)->in('Pennant');
// The integrations boot the sibling packages they adapt, on their migrations.
uses(IntegrationTestCase::class)->in('Integrations');

// Shared helpers, one file per area (Schema, Http, Signing, Agent, ...).
foreach (glob(__DIR__.'/Support/*.php') ?: [] as $helpers) {
    require_once $helpers;
}
