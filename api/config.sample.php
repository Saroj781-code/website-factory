<?php
// Copy this file to config.php (same folder) and fill it in. config.php is git-ignored and
// blocked from the browser by .htaccess. This app has its OWN database — never the admin one.
defined('WF_API') || exit;

return [
    'db_host' => '127.0.0.1',
    'db_port' => 3306,
    'db_name' => 'website_factory_api',
    'db_user' => 'root',
    'db_pass' => '',

    // The same long random text as ONBOARDING_SECRET in the admin's config.php (at least 32 characters).
    // It signs the onboarding links and, later, the admin's "Sync" requests.
    'secret' => '',

    // 'local' shows PHP errors on screen; anything else hides them.
    'env' => 'production',
    'timezone' => 'Asia/Kolkata',
];
