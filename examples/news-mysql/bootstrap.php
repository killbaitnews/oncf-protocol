<?php
declare(strict_types=1);

if (PHP_VERSION_ID < 80200 || PHP_INT_SIZE !== 8) {
    throw new RuntimeException('This example requires 64-bit PHP 8.2 or newer.');
}
foreach (['curl', 'intl', 'mbstring', 'pdo', 'sodium', 'session'] as $extension) {
    if (!extension_loaded($extension)) {
        throw new RuntimeException('Missing PHP extension: ' . $extension);
    }
}
require_once __DIR__ . '/protocol/autoload.php';
require_once __DIR__ . '/src/Site.php';
require_once __DIR__ . '/src/Worker.php';

function demo_runtime(): array
{
    if (!is_file(__DIR__ . '/config.php')) {
        throw new RuntimeException('Copy config.example.php to config.php and configure the domain and MySQL.');
    }
    $settings = require __DIR__ . '/config.php';
    if (strlen($settings['admin_token'] ?? '') < 32 || str_starts_with($settings['admin_token'], 'CHANGE-ME')) {
        throw new RuntimeException('Set a random admin_token of at least 32 characters.');
    }
    $pdo = new PDO($settings['dsn'], $settings['user'], $settings['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $config = new Oncf\Config();
    $config->domain = $settings['domain'];
    $config->adminToken = $settings['admin_token'];
    $config->contacts = $settings['contacts'] ?? [];
    $config->trustedProxies = $settings['trusted_proxies'] ?? [];
    $config->testingAutoApprove = true;
    $config->languages = ['en', 'und'];
    // The UI supports text, replies, edits, deletions and attribution links.
    foreach (['supports_images', 'supports_videos', 'supports_links', 'supports_vote_updates'] as $name) {
        $config->capabilities[$name] = false;
    }
    $app = new Oncf\Application($config, store: new Oncf\Store('', $pdo));
    return [$app, $pdo, $settings];
}
