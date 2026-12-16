<?php
/**
 * Plugin Name: ONCF Federation
 * Description: Federate comments on posts and pages using ONFC_news_url or their own permalink.
 * Version: 1.0.4
 * Requires at least: 6.6
 * Requires PHP: 8.2
 * Author: Rafael Pastor
 * Update URI: false
 * Text Domain: oncf-federation
 */
declare(strict_types=1);

if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/includes/bootstrap.php';
register_activation_hook(__FILE__, [ONCF\WordPress\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [ONCF\WordPress\Plugin::class, 'deactivate']);
add_action('plugins_loaded', static function (): void { ONCF\WordPress\Plugin::instance()->register(); });
