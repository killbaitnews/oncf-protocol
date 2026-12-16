<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'ONCF\\WordPress\\';
    if (!str_starts_with($class, $prefix)) { return; }
    $relative = substr($class, strlen($prefix));
    $file = str_starts_with($relative, 'Protocol\\')
        ? dirname(__DIR__) . '/protocol/' . substr($relative, 9) . '.php'
        : __DIR__ . '/' . $relative . '.php';
    if (is_file($file)) { require_once $file; }
});
require_once __DIR__ . '/compat.php';
