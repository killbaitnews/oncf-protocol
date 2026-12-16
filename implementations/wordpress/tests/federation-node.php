<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('ONCF_WP_TEST_ALLOW_INSTALL') !== '1') { throw new RuntimeException('Disposable CLI installations only.'); }
$request = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$root = (string) getenv('ONCF_FEDERATION_ROOT');
$domain = (string) getenv('ONCF_FEDERATION_DOMAIN');
$_SERVER['HTTP_HOST'] = $domain; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['HTTPS'] = 'on';
if ($request['action'] === 'install') { define('WP_INSTALLING', true); }
require $root . '/wp-load.php';
global $wpdb;
if (!extension_loaded('mysqli') || !($wpdb->dbh instanceof mysqli)) { throw new RuntimeException('Federation tests require real MySQL through mysqli.'); }
require_once ABSPATH . 'wp-admin/includes/plugin.php';
if ($request['action'] === 'install') {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    if (is_blog_installed()) { throw new RuntimeException('Use a fresh, empty test database.'); }
    wp_install('ONCF federation ' . $domain, 'oncf-admin', 'admin@example.invalid', false, '', 'test-only-password');
    $package = new PharData(dirname(__DIR__) . '/dist/oncf-federation.zip');
    $package->extractTo(WP_PLUGIN_DIR, null, true);
    $result = activate_plugin('oncf-federation/oncf-federation.php');
    if (is_wp_error($result)) { throw new RuntimeException($result->get_error_message()); }
    $settings = \ONCF\WordPress\Settings::get(); $settings['enabled'] = true; $settings['languages'] = ['en']; $settings['worker_batch'] = 50;
    update_option(\ONCF\WordPress\Settings::OPTION, $settings, false);
    echo json_encode(['wordpress' => $GLOBALS['wp_version'], 'php' => PHP_VERSION, 'mysql' => $wpdb->db_server_info(), 'domain' => $settings['domain']]); exit;
}
wp_set_current_user((int) get_user_by('login', 'oncf-admin')->ID);
$plugin = \ONCF\WordPress\Plugin::instance();
$result = null;
switch ($request['action']) {
    case 'admin': $result = $plugin->internal($request['route'], (object) json_decode(json_encode($request['body']))); break;
    case 'post':
        $result = wp_insert_post(['post_type' => $request['type'] ?? 'post', 'post_status' => 'publish', 'post_title' => 'Federation article', 'comment_status' => 'open'], true);
        if (!is_wp_error($result)) { update_post_meta($result, 'ONFC_news_url', $request['news']); }
        break;
    case 'create':
        $result = wp_new_comment(wp_slash(['comment_post_ID' => $request['post'], 'comment_content' => $request['content'], 'comment_author' => 'Origin ' . $domain,
            'comment_author_email' => 'private@example.invalid', 'comment_author_url' => '', 'comment_author_IP' => '192.0.2.123', 'comment_agent' => 'ONCF federation test', 'comment_type' => 'comment', 'user_id' => get_current_user_id(), 'comment_parent' => $request['parent'] ?? 0]), true);
        break;
    case 'edit': $result = wp_update_comment(wp_slash(['comment_ID' => $request['id'], 'comment_content' => $request['content']]), true); break;
    case 'votes': $result = update_comment_meta($request['id'], 'ONCF_upvotes', $request['value']); break;
    case 'language': $result = update_comment_meta($request['id'], 'ONCF_language', $request['value']); break;
    case 'import-policy':
        $input = \ONCF\WordPress\Settings::get();
        foreach (['contacts', 'languages', 'proxies', 'keys'] as $name) { $input[$name] = wp_json_encode($input[$name]); }
        $input['operation'] = 'settings'; $input['types'] = array_fill_keys($input['post_types'], 1);
        $input['import_language_mode'] = $request['mode']; $input['import_languages'] = $request['languages']; $input['import_unknown_language'] = $request['unknown'] ?? false;
        (new \ONCF\WordPress\Backoffice($plugin))->execute($input); $result = true; break;
    case 'delete': $result = wp_delete_comment($request['id'], true); break;
    case 'trash': $result = wp_trash_comment($request['id']); break;
    case 'hold': $result = wp_set_comment_status($request['id'], 'hold'); break;
    case 'approve': $result = wp_set_comment_status($request['id'], 'approve'); break;
    case 'capture': $plugin->bridge->captureSafe($request['id']); $result = true; break;
    case 'project': $plugin->bridge->project(); $result = true; break;
    case 'worker':
        $plugin->worker(); $result = get_option('oncf_last_worker');
        if (($result['error'] ?? '') !== '') { throw new RuntimeException('Worker error: ' . $result['error']); }
        break;
    case 'inspect':
        $state = $plugin->engine()->store->transaction(static fn(object $state): object => \ONCF\WordPress\Protocol\Json::copy($state));
        $comments = [];
        foreach (get_comments(['post_id' => $request['post'], 'status' => 'all', 'orderby' => 'comment_ID', 'order' => 'ASC']) as $comment) {
            $id = (int) $comment->comment_ID;
            $comments[] = ['id' => $id, 'parent' => (int) $comment->comment_parent, 'content' => $comment->comment_content, 'status' => $comment->comment_approved,
                'remote' => get_comment_meta($id, '_oncf_remote_id', true), 'payload' => get_comment_meta($id, '_oncf_payload', true), 'email' => $comment->comment_author_email,
                'ip' => $comment->comment_author_IP, 'error' => get_comment_meta($id, '_oncf_export_error', true)];
        }
        $pending = array_filter(get_object_vars($state->outbox ?? new stdClass()), static fn(object $entry): bool => in_array($entry->state, ['queued', 'pending'], true));
        $result = ['comments' => $comments, 'exports' => $state->wp_exports ?? new stdClass(), 'outbox' => (object) $pending, 'deliveries' => $state->outbox ?? new stdClass(), 'streams' => $state->streams ?? new stdClass(),
            'received' => $state->comments ?? new stdClass(), 'operations' => $state->operations ?? new stdClass()];
        break;
    default: throw new RuntimeException('Unknown test action.');
}
if (is_wp_error($result)) { throw new RuntimeException($result->get_error_message()); }
echo json_encode($result, JSON_THROW_ON_ERROR);
