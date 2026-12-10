<?php

return [
    /*
    | Bad-bot, scanner and probe blocking (App\Http\Middleware\GuardTraffic). Search engines and AI
    | answer engines are always allowed. Switched off in the test suite (phpunit.xml).
    */
    'guard_traffic' => (bool) env('GUARD_TRAFFIC', true),
];
