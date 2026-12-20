<?php
declare(strict_types=1);

// Build a standalone ZIP without Composer, secrets, state, or local configuration.
$root = dirname(__DIR__);
if (!is_dir($root . '/dist')) {
    mkdir($root . '/dist', 0755, true);
}
$target = $root . '/dist/oncf-news-mysql.zip';
if (is_file($target)) {
    unlink($target);
}
$zip = new PharData($target);
foreach (['bootstrap.php', 'config.example.php', 'README.md', 'NOTICE.md'] as $name) {
    $zip->addFile($root . '/' . $name, 'oncf-news-mysql/' . $name);
}
foreach (['src', 'public', 'bin', 'tests', 'protocol', 'docs'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        $zip->addFile($file->getPathname(), 'oncf-news-mysql/' . $name);
    }
}
unset($zip);
echo $target . PHP_EOL . 'SHA-256: ' . hash_file('sha256', $target) . PHP_EOL;
