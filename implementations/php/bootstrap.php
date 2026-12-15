<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Oncf\\')) {
        $file = __DIR__ . '/src/' . substr($class, 5) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

if (PHP_VERSION_ID < 80600) {
    throw new RuntimeException('ONCF requires PHP 8.6 or newer.');
}
if (PHP_INT_SIZE !== 8) {
    throw new RuntimeException('ONCF requires a 64-bit PHP runtime.');
}
foreach (['curl', 'intl', 'json', 'mbstring', 'pdo', 'pdo_sqlite', 'sodium'] as $extension) {
    if (!extension_loaded($extension)) {
        throw new RuntimeException('ONCF requires the PHP extension: ' . $extension);
    }
}
