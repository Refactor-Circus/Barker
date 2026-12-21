<?php

declare(strict_types=1);

use RefactorCircus\Barker\Tests\IntegrationTestCase;
use RefactorCircus\Barker\Tests\TestCase;
use RefactorCircus\Standards\Pest\ArchPreset;

uses(TestCase::class)->in('Feature', 'Unit', 'Conformance');
// The integrations boot the sibling packages they adapt, on their migrations.
uses(IntegrationTestCase::class)->in('Integrations');

ArchPreset::register();

// Shared helpers, one file per area (Schema, Http, Signing, Agent, ...).
foreach (glob(__DIR__.'/Support/*.php') ?: [] as $helpers) {
    require_once $helpers;
}
