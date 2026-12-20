<?php
declare(strict_types=1);

// Copy to config.php, outside public/. Never commit real credentials.
return [
    'domain' => 'test.example.com',
    'title' => 'News · ONCF',
    'dsn' => 'mysql:host=localhost;port=3306;dbname=oncf_demo;charset=utf8mb4',
    'user' => 'oncf_demo',
    'password' => 'CHANGE-ME',
    // Generate with: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
    'admin_token' => 'CHANGE-ME-TO-A-RANDOM-SECRET',
    'contacts' => [],
    'trusted_proxies' => [],
];
