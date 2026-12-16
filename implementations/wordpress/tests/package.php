<?php
declare(strict_types=1);

$wordpress = getenv('ONCF_WP_ROOT');
if (getenv('ONCF_WP_TEST_ALLOW_INSTALL') !== '1' || !$wordpress || !is_file($wordpress . '/wp-load.php')) {
    throw new RuntimeException('Package activation requires a disposable WordPress installation and ONCF_WP_TEST_ALLOW_INSTALL=1.');
}
$_SERVER['HTTP_HOST'] = 'wordpress.example'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['HTTPS'] = 'on';
require $wordpress . '/wp-load.php';
global $wpdb;
if (getenv('ONCF_WP_TEST_REQUIRE_MYSQL') === '1' && (!extension_loaded('mysqli') || !($wpdb->dbh instanceof mysqli))) {
    throw new RuntimeException('This run requires a real MySQL connection through mysqli.');
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_set_current_user((int) get_user_by('login', 'oncf-admin')->ID);
$archive = dirname(__DIR__) . '/dist/oncf-federation.zip';
if (!is_file($archive)) { throw new RuntimeException('Build the plugin ZIP before testing package activation.'); }
if (class_exists(\ONCF\WordPress\Plugin::class, false)) { throw new RuntimeException('Use a disposable installation without an already active ONCF plugin for this check.'); }
$package = new PharData($archive);
$package->extractTo(WP_PLUGIN_DIR, null, true);
$pluginFile = 'oncf-federation/oncf-federation.php';
$error = activate_plugin($pluginFile);
if (is_wp_error($error)) { throw new RuntimeException($error->get_error_message()); }
if (!is_plugin_active($pluginFile)) { throw new RuntimeException('The packaged plugin did not activate.'); }
$class = new ReflectionClass(\ONCF\WordPress\Plugin::class);
if (realpath(dirname($class->getFileName(), 2)) !== realpath(WP_PLUGIN_DIR . '/oncf-federation')) {
    throw new RuntimeException('The test did not load the installed ZIP contents.');
}
$app = \ONCF\WordPress\Plugin::instance()->engine();
$document = $app->discovery->local();
if ($document->protocol !== 'ONCF' || $document->domain !== 'wordpress.example') { throw new RuntimeException('The installed plugin identity is inconsistent.'); }
$metadata = get_plugin_data(WP_PLUGIN_DIR . '/' . $pluginFile, false, false);
echo 'PASS Installed ZIP ' . $metadata['Version'] . ' activated on WordPress ' . $GLOBALS['wp_version'] . ' / PHP ' . PHP_VERSION . ".\n";
