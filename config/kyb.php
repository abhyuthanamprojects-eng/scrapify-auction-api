<?php

return [
    // Staging overrides are disabled unless explicitly enabled and allowlisted.
    'staging_manual_approval' => env('KYB_STAGING_MANUAL_APPROVAL', false),
    'staging_test_emails' => array_filter(array_map('trim', explode(',', env('KYB_STAGING_TEST_EMAILS', '')))),
];
