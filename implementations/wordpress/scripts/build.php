<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$source = $root . '/oncf-federation';
$destination = $root . '/dist';
if (!is_dir($destination) && !mkdir($destination, 0755, true)) { throw new RuntimeException('Cannot create the package directory.'); }
$file = $destination . '/oncf-federation.zip';
if (realpath(dirname($file)) !== realpath($destination)) { throw new RuntimeException('The package path is outside the distribution directory.'); }
if (is_file($file)) { unlink($file); }
$zip = new PharData($file, 0, null, Phar::ZIP);
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
$count = 0;
foreach ($iterator as $item) {
    if (!$item->isFile() || !in_array(strtolower($item->getExtension()), ['php', 'txt', 'md', 'css', 'js', 'json'], true)) { continue; }
    $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($source) + 1));
    $zip->addFile($item->getPathname(), 'oncf-federation/' . $relative); $count++;
}
if (!$zip->offsetExists('oncf-federation/oncf-federation.php')) { throw new RuntimeException('The plugin entry file is missing from the package.'); }
echo "Built $file ($count source files).\n";
