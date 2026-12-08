<?php

declare(strict_types=1);

use App\Infrastructure\Telemetry\ServiceInstanceSlot;

// Loaded by Composer's autoloader (composer.json, autoload.files) after the OpenTelemetry packages registered themselves
// and before anything builds the SDK's resource: every entry point (public/index.php, artisan) runs it first.
ServiceInstanceSlot::boot();
