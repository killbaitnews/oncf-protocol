<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
$wordpress = getenv('ONCF_WP_ROOT');
if (!$wordpress || !is_file($wordpress . '/wp-load.php')) { throw new RuntimeException('Set ONCF_WP_ROOT to a disposable WordPress installation with its database configured.'); }
if (getenv('ONCF_WP_TEST_ALLOW_INSTALL') !== '1') { throw new RuntimeException('Set ONCF_WP_TEST_ALLOW_INSTALL=1 only for a disposable WordPress test database.'); }
define('WP_INSTALLING', true);
$_SERVER['HTTP_HOST'] = 'wordpress.example'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['HTTPS'] = 'on';
require $wordpress . '/wp-load.php';
global $wpdb;
if (getenv('ONCF_WP_TEST_REQUIRE_MYSQL') === '1' && (!extension_loaded('mysqli') || !($wpdb->dbh instanceof mysqli))) {
    throw new RuntimeException('This run requires a real MySQL connection through mysqli.');
}
echo 'Environment: WordPress ' . $GLOBALS['wp_version'] . '; PHP ' . PHP_VERSION . '; database ' . (extension_loaded('mysqli') && $wpdb->dbh instanceof mysqli ? 'MySQL ' . $wpdb->db_server_info() : get_class($wpdb)) . ".\n";
add_filter('pre_wp_mail', static fn(): bool => true);
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
if (!is_blog_installed()) { wp_install('ONCF integration tests', 'oncf-admin', 'admin@example.invalid', false, '', 'test-only-password'); }
wp_set_current_user((int) get_user_by('login', 'oncf-admin')->ID);
require_once $root . '/implementations/wordpress/oncf-federation/oncf-federation.php';
\ONCF\WordPress\Plugin::activate();
\ONCF\WordPress\Plugin::instance()->register();
\ONCF\WordPress\Plugin::instance()->metadata();
