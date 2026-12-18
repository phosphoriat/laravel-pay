<?php

return [
    'url' => env('EXPORTER_BANK_URL'),
    // Enable resubmission only if the bank guarantees deduplication.
    'allow_replay' => env('EXPORTER_BANK_ALLOW_REPLAY', false),
    'token' => env('EXPORTER_BANK_TOKEN'),
];
