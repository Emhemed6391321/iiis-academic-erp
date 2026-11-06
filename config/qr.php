<?php

return [
    // Kill switch: when false the QR endpoints answer 503 QR_UNAVAILABLE.
    'enabled' => (bool) env('QR_ENABLED', true),
    'ecc' => 'M',
    'max_payload' => 1000,
];
