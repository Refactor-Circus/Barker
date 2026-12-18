<?php

declare(strict_types=1);

use RefactorCircus\Barker\Tests\TestCase;
use RefactorCircus\Standards\Pest\ArchPreset;

// tests/Integrations boots its own TestCase (group 9).
uses(TestCase::class)->in('Feature', 'Unit', 'Conformance');

ArchPreset::register();

// Shared helpers, one file per area (Schema, Http, Signing, Agent, ...).
foreach (glob(__DIR__.'/Support/*.php') ?: [] as $helpers) {
    require_once $helpers;
}
