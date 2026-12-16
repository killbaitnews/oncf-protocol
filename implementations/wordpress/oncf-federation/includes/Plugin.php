<?php
declare(strict_types=1);
namespace ONCF\WordPress;

use ONCF\WordPress\Protocol\{Application, Config, HttpRequest, Json, Store, Validation};

final class Plugin
{
    private static ?self $instance = null;
    private ?Application $application = null;
    public readonly Bridge $bridge;
    public function __construct() { $this->bridge = new Bridge($this); }
    public static function instance(): self { return self::$instance ??= new self(); }
    public function register(): void {
        add_filter('cron_schedules', static function (array $schedules): array { $schedules['oncf_minute'] = ['interval' => 60, 'display' => 'Every minute (ONCF)']; return $schedules; });
        add_action('init', [$this, 'metadata']); add_action('init', [$this, 'route'], 0);
        add_action('oncf_worker', [$this, 'worker']);
        add_action('admin_menu', [(new Backoffice($this)), 'menu']);
        add_action('admin_post_oncf_action', [(new Backoffice($this)), 'submit']);
        add_action('admin_notices', [$this, 'notices']);
        add_action('add_meta_boxes', [$this, 'metaBox']);
        add_action('save_post', [$this, 'savePost'], 30, 2);
        add_action('added_post_meta', [$this, 'metaChanged'], 10, 4);
        add_action('updated_post_meta', [$this, 'metaChanged'], 10, 4);
        add_action('deleted_post_meta', [$this, 'metaChanged'], 10, 4);
        $this->bridge->register();
        if (!wp_next_scheduled('oncf_worker')) { wp_schedule_event(time() + 60, 'oncf_minute', 'oncf_worker'); }
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('oncf worker', function (): void { $this->worker(); \WP_CLI::success('ONCF worker pass completed.'); });
        }
    }
    public static function activate(bool $networkWide = false): void {
        if ($networkWide) { wp_die('Activate ONCF separately on each site. Network-wide activation is not supported.'); }
        if ($errors = Settings::requirements()) { wp_die(esc_html(implode(' ', $errors))); }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$wpdb->prefix}oncf_state (
            id bigint(20) unsigned NOT NULL,
            revision bigint(20) unsigned NOT NULL DEFAULT 0,
            document longtext NOT NULL,
            PRIMARY KEY  (id)
        ) $collate;");
        dbDelta("CREATE TABLE {$wpdb->prefix}oncf_articles (
            post_id bigint(20) unsigned NOT NULL,
            url_hash char(64) NOT NULL,
            news_url text NOT NULL,
            PRIMARY KEY  (post_id),
            KEY url_hash (url_hash)
        ) $collate;");
        dbDelta("CREATE TABLE {$wpdb->prefix}oncf_projection (
            remote_hash char(64) NOT NULL,
            post_id bigint(20) unsigned NOT NULL,
            remote_id text NOT NULL,
            comment_id bigint(20) unsigned NOT NULL DEFAULT 0,
            fingerprint char(64) NOT NULL DEFAULT '',
            suppressed tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY  (remote_hash,post_id)
        ) $collate;");
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->prefix}oncf_state (id,revision,document) VALUES(1,0,%s)", '{}'));
        add_option(Settings::OPTION, Settings::defaults(), '', false);
        add_option('oncf_author_salt', bin2hex(random_bytes(32)), '', false);
        add_option('oncf_index_cursor', 0, '', false);
        add_rewrite_rule('^\\.well-known/oncf\\.json$', 'index.php', 'top');
        add_rewrite_rule('^oncf/v1/.*$', 'index.php', 'top');
        flush_rewrite_rules();
    }
    public static function deactivate(): void {
        global $wpdb;
        // Without the renderer, keep imported content out of the public comment stream.
        $rows = $wpdb->get_results("SELECT p.comment_id,p.post_id FROM {$wpdb->prefix}oncf_projection p JOIN {$wpdb->comments} c ON c.comment_ID=p.comment_id WHERE c.comment_approved='1'");
        $posts = [];
        foreach ($rows ?: [] as $row) {
            $wpdb->update($wpdb->comments, ['comment_approved' => '0'], ['comment_ID' => (int) $row->comment_id]); clean_comment_cache((int) $row->comment_id); $posts[(int) $row->post_id] = true;
        }
        foreach (array_keys($posts) as $postId) { wp_update_comment_count_now($postId); }
        wp_clear_scheduled_hook('oncf_worker'); flush_rewrite_rules();
    }
    public function engine(): Application {
        if ($errors = Settings::requirements()) { throw new \RuntimeException(implode(' ', $errors)); }
        return $this->application ??= new Application(Settings::config(), apply_filters('oncf_clock', null), apply_filters('oncf_transport', null));
    }
    public function resetEngine(): void { $this->application = null; }
    public function internal(string $route, object $body): object {
        $app = $this->engine();
        $response = $app->admin->handle(new HttpRequest('POST', '/admin/oncf/' . $route, ['Authorization' => 'Bearer ' . $app->config->adminToken], Json::encode($body)));
        $result = Json::parse($response->body);
        if ($response->status !== 200) { throw new \RuntimeException((string) ($result->code ?? 'Administration failed.')); }
        return $result;
    }
    public function metadata(): void {
        foreach (['post', 'page'] as $type) {
            register_post_meta($type, 'ONFC_news_url', ['type' => 'string', 'single' => true, 'default' => '', 'description' => 'Original news URL used to federate comments. Empty uses this post or page permalink.',
                'show_in_rest' => ['schema' => ['type' => 'string', 'pattern' => '^(https://[^\\s]+)?$']],
                'auth_callback' => static fn(bool $allowed, string $key, int $id): bool => current_user_can('edit_post', $id)]);
        }
    }
    public function metaBox(): void {
        add_meta_box('oncf-news', 'ONCF federation', function (\WP_Post $post): void {
            wp_nonce_field('oncf_news_' . $post->ID, 'oncf_news_nonce');
            echo '<p><label for="oncf-news-url">Original news URL (ONFC_news_url)</label></p><input class="widefat" id="oncf-news-url" name="ONFC_news_url" type="url" value="' . esc_attr((string) get_post_meta($post->ID, 'ONFC_news_url', true)) . '" placeholder="https://news.example/article">';
            echo '<p>Leave empty to use this post or page permalink. Existing federated comments keep their original news URL.</p>';
        }, ['post', 'page'], 'side');
    }
    public function savePost(int $id, \WP_Post $post): void {
        if (wp_is_post_revision($id) || wp_is_post_autosave($id)) { return; }
        if (isset($_POST['oncf_news_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['oncf_news_nonce'])), 'oncf_news_' . $id) && current_user_can('edit_post', $id)) {
            $url = trim((string) wp_unslash($_POST['ONFC_news_url'] ?? ''));
            try {
                if ($url !== '') { Validation::httpsUrl($url); update_post_meta($id, 'ONFC_news_url', $url); }
                else { delete_post_meta($id, 'ONFC_news_url'); }
            } catch (\Throwable) { set_transient('oncf_notice_' . get_current_user_id(), 'The original news URL must be a valid HTTPS URL.', 60); }
        }
        $this->bridge->indexPost($id);
        if (!$this->bridge->publicPost($post)) { $this->bridge->withdrawPost($id); }
    }
    public function metaChanged(mixed $metaId, int $id, string $key, mixed $value): void { if ($key === 'ONFC_news_url') { $this->bridge->indexPost($id); } }
    public function route(): void {
        $target = (string) ($_SERVER['REQUEST_URI'] ?? '/'); $path = explode('?', $target, 2)[0];
        if ($path !== '/.well-known/oncf.json' && !str_starts_with($path, '/oncf/v1/')) { return; }
        if (!Settings::get()['enabled']) { status_header(503); header('Content-Type: application/json'); echo '{"code":"service_unavailable"}'; exit; }
        try {
            $app = $this->engine(); $headers = function_exists('getallheaders') ? getallheaders() : [];
            if (!$headers) { foreach ($_SERVER as $key => $value) { if (str_starts_with($key, 'HTTP_')) { $headers[str_replace('_', '-', substr($key, 5))] = $value; } } $headers['Content-Type'] = $_SERVER['CONTENT_TYPE'] ?? ''; }
            $request = new HttpRequest((string) ($_SERVER['REQUEST_METHOD'] ?? ''), $target, $headers, (string) file_get_contents('php://input', false, null, 0, 1048577), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            try { $request->source = $app->source($request->source, $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null); $response = $app->gateway->handle($request); }
            catch (\ONCF\WordPress\Protocol\ProtocolError $e) { $response = $app->gateway->signed($request, 'unknown', \ONCF\WordPress\Protocol\Outcome::error($e->http, $e->protocolCode)); }
            status_header($response->status); foreach ($response->headers as $name => $value) { header($name . ': ' . $value); }
            echo $response->body;
        } catch (\Throwable) { status_header(503); header('Content-Type: application/json'); echo '{"code":"service_unavailable"}'; }
        exit;
    }
    public function worker(): void {
        if (!Settings::get()['enabled']) { return; }
        $app = $this->engine(); $owner = bin2hex(random_bytes(16));
        $acquired = $app->store->transaction(static function (object $state) use ($owner): bool {
            if (($state->wp_worker->until ?? 0) > time()) { return false; }
            $state->wp_worker = Json::object(['owner' => $owner, 'until' => time() + 300]); return true;
        });
        if (!$acquired) { return; }
        try {
            $this->bridge->indexBatch(); $this->bridge->reconcileDirty(); $this->bridge->backfill(); $this->bridge->project();
            $app->outbox->tick((int) Settings::get()['worker_batch']);
            $app->store->transaction(function (object $state) use ($app): void { foreach (Store::section($state, 'negotiations') as $record) { $app->negotiations->expire($record); } });
            update_option('oncf_last_worker', ['time' => time(), 'error' => ''], false);
        } catch (\Throwable $e) {
            update_option('oncf_last_worker', ['time' => time(), 'error' => $e instanceof \ONCF\WordPress\Protocol\ProtocolError ? $e->protocolCode : 'Worker processing failed.'], false);
        } finally {
            $app->store->transaction(static function (object $state) use ($owner): void { if (($state->wp_worker->owner ?? '') === $owner) { unset($state->wp_worker); } });
        }
    }
    public function notices(): void {
        if (!current_user_can('manage_options')) { return; }
        $message = get_transient('oncf_notice_' . get_current_user_id());
        if ($message) { delete_transient('oncf_notice_' . get_current_user_id()); echo '<div class="notice notice-info"><p>' . esc_html((string) $message) . '</p></div>'; }
        foreach (Settings::requirements() as $error) { echo '<div class="notice notice-error"><p>ONCF: ' . esc_html($error) . '</p></div>'; }
    }
}
