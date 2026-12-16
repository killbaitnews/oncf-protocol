<?php
declare(strict_types=1);
namespace ONCF\WordPress;

use ONCF\WordPress\Protocol\{Application, Config, Json, Store, Validation};

final class Backoffice
{
    private const TABS = ['general' => 'General', 'peers' => 'Peers and agreements', 'requests' => 'Federation requests', 'queue' => 'Delivery queue', 'moderation' => 'Moderation', 'diagnostics' => 'Diagnostics'];
    public function __construct(private Plugin $plugin) {}
    public function menu(): void { add_menu_page('ONCF Federation', 'ONCF Federation', 'manage_options', 'oncf-federation', [$this, 'render'], 'dashicons-networking'); }
    private function begin(string $operation, string $tab, array $hidden = []): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:12px 0">';
        wp_nonce_field('oncf_admin', 'oncf_nonce');
        foreach (array_merge(['action' => 'oncf_action', 'operation' => $operation, 'tab' => $tab], $hidden) as $key => $value) { echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '">'; }
    }
    private function input(string $name, string $label, string $value = '', string $type = 'text', bool $required = false): void {
        echo '<p><label>' . esc_html($label) . '<br><input class="regular-text" type="' . esc_attr($type) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" ' . ($required ? 'required' : '') . '></label></p>';
    }
    private function area(string $name, string $label, mixed $value): void {
        echo '<p><label>' . esc_html($label) . '<br><textarea class="large-text code" rows="4" name="' . esc_attr($name) . '">' . esc_textarea(is_string($value) ? $value : wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . '</textarea></label></p>';
    }
    private function checkbox(string $name, string $label, bool $checked): void { echo '<p><label><input type="checkbox" name="' . esc_attr($name) . '" value="1" ' . checked($checked, true, false) . '> ' . esc_html($label) . '</label></p>'; }
    private function finish(string $label): void { submit_button($label, 'secondary'); echo '</form>'; }
    private function quick(string $operation, string $tab, array $hidden, string $label): void { $this->begin($operation, $tab, $hidden); $this->finish($label); }
    public function render(): void {
        if (!current_user_can('manage_options')) { wp_die('You do not have permission to manage ONCF.', '', ['response' => 403]); }
        $tab = sanitize_key((string) ($_GET['tab'] ?? 'general')); if (!isset(self::TABS[$tab])) { $tab = 'general'; }
        echo '<div class="wrap"><h1>ONCF Federation</h1><p>Share approved comments on public posts and pages using ONFC_news_url, with the permalink as the fallback.</p><nav class="nav-tab-wrapper">';
        foreach (self::TABS as $key => $label) { echo '<a class="nav-tab' . ($key === $tab ? ' nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=oncf-federation&tab=' . $key)) . '">' . esc_html($label) . '</a>'; }
        echo '</nav>';
        try { if ($tab === 'general') { $this->general(); } else { $this->{$tab}(); } }
        catch (\Throwable $e) { echo '<div class="notice notice-error"><p>' . esc_html($e->getMessage()) . '</p></div>'; }
        echo '</div>';
    }
    private function general(): void {
        $s = Settings::get();
        echo '<h2>Participating websites directory</h2><p>Request a voluntary public listing in the ONCF GitHub directory. The form opens with your website name, domain and saved imported-comment language selection filled in. Save language changes before opening the form. GitHub will provide a domain verification file; publication requires a maintainer to review and merge a pull request.</p>';
        echo '<p><a class="button button-secondary" target="_blank" rel="noopener noreferrer" href="' . esc_url($this->directoryURL()) . '">Submit to the ONCF directory</a></p>';
        echo '<p>Enable federation and make your discovery document publicly accessible before verification. Do not submit private keys or passwords. Directory inclusion does not authorize federation or certify protocol conformance.</p>';
        $this->begin('settings', 'general');
        $this->checkbox('enabled', 'Enable federation', (bool) $s['enabled']);
        $this->input('domain', 'Federation domain (bound to the saved identity)', $s['domain'], 'text', true);
        $this->input('key_id', 'Active Ed25519 key ID', $s['key_id'], 'text', true);
        echo '<p>The managed key is generated automatically. External private keys are never displayed here. Leave the secret field empty to retain its current value.</p>';
        $this->input('secret', 'External secret key (Base64URL, optional)', '', 'password'); $this->input('public', 'External public key (Base64URL, optional)', $s['public']);
        $this->checkbox('use_managed_key', 'Use the saved managed key instead of an external key', false);
        $this->area('keys', 'Additional public key records (JSON array; active key excluded)', $s['keys']);
        echo '<p>For rotation, publish both keys, keep the old key rotating for seven days, then mark it revoked. Never change the material of an existing key ID.</p>';
        $this->checkbox('automatic', 'Allow new federation requests (manual approval remains mandatory)', (bool) $s['automatic']);
        $this->input('rate', 'Signed requests per sender domain per minute', (string) $s['rate'], 'number', true);
        $this->input('worker_batch', 'Maximum delivery attempts per worker pass (1–50)', (string) $s['worker_batch'], 'number', true);
        $this->area('contacts', 'Coordination email addresses (JSON string array, maximum five)', $s['contacts']);
        $this->area('languages', 'Advertised comment languages and local default (JSON array; first language is the export default)', $s['languages']);
        echo '<h2>Imported comment languages</h2><p>The initial selection uses the WordPress site language. Languages are grouped without regional or script variants: Spanish includes comments from Spain, Mexico and other Spanish-speaking regions.</p>';
        echo '<p><label><input type="radio" name="import_language_mode" value="all" ' . checked($s['import_language_mode'], 'all', false) . '> All languages</label><br><label><input type="radio" name="import_language_mode" value="selected" ' . checked($s['import_language_mode'], 'selected', false) . '> Selected languages</label></p>';
        echo '<p><label>Languages to display<br><select name="import_languages[]" multiple size="10" class="regular-text">';
        foreach (Settings::importLanguageOptions() as $code => $label) { echo '<option value="' . esc_attr($code) . '" ' . selected(in_array($code, $s['import_languages'], true), true, false) . '>' . esc_html($label) . '</option>'; }
        echo '</select></label></p>';
        $this->checkbox('import_unknown_language', 'Include comments with an unknown or private-use language when selected languages are enabled', (bool) $s['import_unknown_language']);
        echo '<p>All languages includes unknown languages. This filter controls local display only; protocol operations are still accepted and processed. Workers reconcile existing comments after changes. Locally moderated comments remain moderated. Content is not translated or detected automatically.</p>';
        $this->area('proxies', 'Trusted reverse proxy IPs or CIDRs (JSON string array)', $s['proxies']);
        echo '<h2>Content types</h2>';
        foreach (['post' => 'Posts', 'page' => 'Pages'] as $type => $label) { $this->checkbox('types[' . $type . ']', $label, in_array($type, $s['post_types'], true)); }
        $this->checkbox('share_existing', 'Include existing approved comments when outgoing federation is enabled', (bool) $s['share_existing']);
        echo '<h2>Capabilities</h2>';
        foreach ($s['capabilities'] as $name => $enabled) {
            if (in_array($name, ['supports_new_comments', 'supports_deletions', 'links_to_original_author_profile'], true)) { continue; }
            $this->checkbox('capabilities[' . $name . ']', $name, (bool) $enabled);
        }
        echo '<p>Comments and deletions are mandatory. Opaque foreign author IDs do not define profile URLs, so author profile links are not offered. Media is displayed as explicit attachment links without automatic downloads.</p>';
        $this->finish('Save configuration');
    }
    public function directoryURL(): string {
        $domain = Settings::get()['domain'];
        $home = home_url('/');
        $website = wp_parse_url($home, PHP_URL_HOST) === $domain && wp_parse_url($home, PHP_URL_SCHEME) === 'https' ? $home : 'https://' . $domain . '/';
        return 'https://github.com/rafapedroche/oncf-protocol/issues/new?' . http_build_query(['template' => 'directory-registration.yml', 'website_name' => mb_substr(wp_specialchars_decode(wp_strip_all_tags(get_bloginfo('name')), ENT_QUOTES), 0, 120),
            'domain' => $domain, 'website_url' => $website, 'supported_languages' => Settings::directoryLanguages()], '', '&', PHP_QUERY_RFC3986);
    }
    private function state(): object { return $this->plugin->engine()->store->transaction(static fn(object $state): object => Json::copy($state)); }
    private function peers(): void {
        $state = $this->state();
        echo '<h2>Current peers</h2><table class="widefat striped"><thead><tr><th>Domain</th><th>Status and IDs</th><th>Actions</th></tr></thead><tbody>';
        foreach (Store::section($state, 'peers') as $domain => $peer) {
            echo '<tr><td>' . esc_html($domain) . '</td><td>' . esc_html(($peer->authorized ?? false) ? 'Authorized' : 'Not authorized') . '<br>Relationship: ' . esc_html($peer->relationship_id ?? '') . '<br>Agreement: ' . esc_html($peer->agreement_id ?? '') . '<br>Outgoing: ' . esc_html(($peer->outgoing ?? false) ? 'Active' : 'Paused') . '</td><td>';
            foreach (['enable-outgoing' => 'Verify health and enable outgoing', 'pause' => 'Pause outgoing', 'revoke' => 'Revoke consent', 'accept' => 'Accept incoming', 'stop' => 'Pause incoming'] as $action => $label) { $this->quick('peer', 'peers', ['domain' => $domain, 'peer_action' => $action], $label); }
            echo '</td></tr>';
        }
        echo '</tbody></table><h2>Save a manually agreed rule record</h2>';
        $this->begin('rules', 'peers'); $this->input('domain', 'Peer domain', '', 'text', true); $this->input('agreement_id', 'Shared agreement UUID v4', Validation::newUuid(), 'text', true);
        foreach (Config::LINKS as $field) { if ($field !== 'links_to_original_author_profile') { $this->checkbox('links[' . $field . ']', $field, false); } }
        $this->area('source_ips', 'Allowed source IPs or CIDRs (JSON array; empty means no IP restriction)', []);
        $this->area('ip_scope', 'Additional IP restriction scopes (JSON array: health, control, federation-requests)', []); $this->finish('Save agreed rules');
        echo '<h2>Manual activation</h2><p>Coordinate these two UUIDs and the exact rule record with the peer before activation.</p>';
        $this->begin('activate', 'peers'); $this->input('domain', 'Peer domain', '', 'text', true); $this->input('relationship_id', 'Shared relationship UUID v4', '', 'text', true); $this->input('agreement_id', 'Shared agreement UUID v4', '', 'text', true); $this->finish('Activate incoming authorization');
    }
    private function requests(): void {
        $state = $this->state(); echo '<h2>Incoming requests</h2>';
        foreach (Store::section($state, 'negotiations') as $request) {
            echo '<div class="card"><h3>' . esc_html($request->requesting_domain) . '</h3><p>' . esc_html($request->request_id . ' · ' . $request->state . ' · Expires: ' . $request->expires_at) . '</p>';
            $emails = Store::section($state, 'negotiation_contacts')->{$request->requesting_domain . '|' . $request->request_id} ?? [];
            if ($emails) { echo '<p>Coordination contacts: ' . esc_html(implode(', ', $emails)) . '</p>'; }
            if (in_array($request->state, ['pending', 'accepted'], true)) {
                $this->begin('decision', 'requests', ['domain' => $request->requesting_domain, 'request_id' => $request->request_id]);
                $this->input('agreement_id', 'Previously agreed UUID', Store::section($state, 'rules')->{$request->requesting_domain}->agreement_id ?? '');
                echo '<button class="button" name="decision" value="accept">Approve provisional request</button> <button class="button" name="decision" value="reject">Reject request</button></form>';
            } echo '</div>';
        }
        echo '<h2>Outgoing requests</h2>';
        foreach (Store::section($state, 'outgoing_intents') as $domain => $intent) {
            echo '<div class="card"><h3>' . esc_html($domain) . '</h3><p>' . esc_html($intent->request_id . ' · ' . $intent->request_state) . '</p>';
            foreach (['confirm' => 'Prepare incoming and confirm agreement', 'cancel' => 'Cancel unconfirmed request', 'resolve' => 'Resolve terminal intent'] as $action => $label) { $this->quick('request', 'requests', ['domain' => $domain, 'request_action' => $action], $label); } echo '</div>';
        }
        $this->begin('request', 'requests', ['request_action' => 'start']); $this->input('domain', 'Peer domain', '', 'text', true); $this->finish('Start federation request');
    }
    private function queue(): void {
        $state = $this->state(); $items = array_reverse(get_object_vars(Store::section($state, 'outbox')), true);
        echo '<h2>Delivery queue</h2><p>Showing the latest 100 items. Recovery retains the exact original body and respects existing polling deadlines.</p><table class="widefat striped"><tr><th>Peer / operation</th><th>Status</th><th>Recovery</th></tr>';
        foreach (array_slice($items, 0, 100, true) as $key => $item) {
            $id = substr($key, strlen($item->domain) + 1);
            echo '<tr><td>' . esc_html($item->domain) . '<br><code>' . esc_html($id) . '</code><br>' . esc_html($item->body->operation ?? $item->endpoint) . '</td><td>' . esc_html($item->state) . '<br>Attempts: ' . esc_html((string) $item->attempts) . '<br>' . esc_html($item->last_error ?? '') . '<br>Next attempt: ' . esc_html(gmdate('Y-m-d H:i:s', min((int) $item->next_at, 253402300799))) . ' UTC</td><td>';
            if (isset($item->body) && in_array($item->state, ['queued', 'pending', 'recovery_required'], true)) { $this->quick('recover', 'queue', ['domain' => $item->domain, 'operation_id' => $id], 'Explicitly recover'); }
            echo '</td></tr>';
        }
        echo '</table><h2>Replace a verified pre-admission rejection</h2>'; $this->begin('replace', 'queue'); $this->input('domain', 'Peer domain', '', 'text', true); $this->input('operation_id', 'Rejected operation UUID', '', 'text', true); $this->area('replacement', 'Corrected origin operation without a sequence (JSON object)', '{}'); $this->checkbox('pre_admission_rejection', 'I verified that the receiver never admitted this operation', false); $this->finish('Queue replacement');
        echo '<h2>Explicit gap recovery</h2><p>A skip requires a consumed create and cannot abandon a transmitted unresolved delete.</p>'; $this->begin('skip', 'queue'); $this->input('domain', 'Peer domain', '', 'text', true); $this->input('comment_id', 'Local origin comment ID', '', 'text', true); $this->finish('Queue a skip operation');
        $this->quick('run', 'queue', [], 'Schedule a worker pass now');
    }
    private function moderation(): void {
        $state = $this->state(); echo '<h2>Blocked origin authors</h2><p>Blocks silently suppress federation content. Local moderation of imported WordPress comments never sends origin updates or deletions.</p>';
        echo '<pre>' . esc_html(wp_json_encode(Store::section($state, 'blocks'), JSON_PRETTY_PRINT)) . '</pre>';
        $this->begin('block', 'moderation'); $this->input('domain', 'Origin domain', '', 'text', true); $this->input('author_id', 'Opaque origin author ID', '', 'text', true); $this->checkbox('blocked', 'Block this author', true); $this->finish('Save author policy');
        echo '<h2>Recent received authors</h2><table class="widefat striped"><tr><th>Origin</th><th>Opaque author ID</th><th>Comment ID</th></tr>';
        foreach (array_slice(get_object_vars(Store::section($state, 'comments')), -50) as $comment) { echo '<tr><td>' . esc_html($comment->original_domain) . '</td><td><code>' . esc_html($comment->author_id) . '</code></td><td>' . esc_html($comment->id) . '</td></tr>'; } echo '</table>';
    }
    private function diagnostics(): void {
        $app = $this->plugin->engine(); $last = get_option('oncf_last_worker', []);
        echo '<h2>Runtime and identity</h2><p>Protocol: ' . esc_html(Config::VERSION) . '<br>Domain: ' . esc_html($app->config->domain) . '<br>Public key: <code>' . esc_html($app->identity->public) . '</code><br>Key created: ' . esc_html($app->identity->createdAt) . '</p>';
        echo '<p>Discovery: <a href="' . esc_url('https://' . $app->config->domain . '/.well-known/oncf.json') . '">' . esc_html('https://' . $app->config->domain . '/.well-known/oncf.json') . '</a></p>';
        echo '<p>Last worker: ' . esc_html(isset($last['time']) ? gmdate('Y-m-d H:i:s', $last['time']) . ' UTC' : 'Not run yet') . '<br>' . esc_html($last['error'] ?? '') . '</p><p>WP-Cron depends on site traffic. For regular delivery, run a system scheduler calling <code>wp cron event run oncf_worker</code> or <code>wp oncf worker</code> every minute.</p>';
        echo '<h2>Maintenance</h2>'; $this->quick('run', 'diagnostics', [], 'Schedule worker now'); $this->quick('index', 'diagnostics', [], 'Rebuild news URL index'); $this->quick('backfill', 'diagnostics', [], 'Queue existing approved comments');
        echo '<p>Deactivation preserves protocol history, keys and comment mappings. Tables and identities are never automatically erased.</p>';
    }
    public function submit(): void {
        if (!current_user_can('manage_options')) { wp_die('You do not have permission to manage ONCF.', '', ['response' => 403]); }
        if (!wp_verify_nonce((string) ($_POST['oncf_nonce'] ?? ''), 'oncf_admin')) { wp_die('Invalid or expired security token.', '', ['response' => 403]); }
        $input = wp_unslash($_POST); $tab = sanitize_key((string) ($input['tab'] ?? 'general'));
        try { $this->execute($input); $message = 'ONCF configuration or requested action saved.'; }
        catch (\Throwable $e) { $message = 'ONCF: ' . $e->getMessage(); }
        set_transient('oncf_notice_' . get_current_user_id(), $message, 60);
        wp_safe_redirect(admin_url('admin.php?page=oncf-federation&tab=' . (isset(self::TABS[$tab]) ? $tab : 'general'))); exit;
    }
    public function execute(array $input): void {
        $operation = (string) ($input['operation'] ?? '');
        if ($operation === 'settings') {
            $input['post_types'] = array_keys(array_filter((array) ($input['types'] ?? [])));
            $settings = Settings::parse($input); $candidate = new Application(Settings::config($settings)); $candidate->discovery->local();
            update_option(Settings::OPTION, $settings, false); $this->plugin->resetEngine(); update_option('oncf_index_cursor', 0, false);
            update_option('oncf_projection_offset', 0, false); wp_schedule_single_event(time() + 1, 'oncf_worker'); return;
        }
        if (in_array($operation, ['run', 'index', 'backfill'], true)) {
            if ($operation === 'index') { update_option('oncf_index_cursor', 0, false); }
            if ($operation === 'backfill') { update_option('oncf_backfill_cursor', 0, false); }
            wp_schedule_single_event(time() + 1, 'oncf_worker'); return;
        }
        $domain = Validation::domain(trim((string) ($input['domain'] ?? '')));
        $payload = new \stdClass(); $route = '';
        switch ($operation) {
            case 'rules':
                $payload->agreement_id = trim((string) ($input['agreement_id'] ?? '')); $payload->links = new \stdClass();
                foreach (Config::LINKS as $field) { $payload->links->{$field} = !empty($input['links'][$field]); }
                $payload->source_ips = Json::parse((string) ($input['source_ips'] ?? '[]')); $payload->ip_scope = Json::parse((string) ($input['ip_scope'] ?? '[]')); $route = "peers/$domain/rules"; break;
            case 'activate': $payload->agreement_id = trim((string) ($input['agreement_id'] ?? '')); $payload->relationship_id = trim((string) ($input['relationship_id'] ?? '')); $route = "peers/$domain/activate"; break;
            case 'peer':
                $action = (string) ($input['peer_action'] ?? '');
                if (in_array($action, ['accept', 'stop'], true)) { $payload->accepting = $action === 'accept'; $action = 'acceptance'; }
                if (!in_array($action, ['acceptance', 'enable-outgoing', 'pause', 'revoke'], true)) { throw new \RuntimeException('Unknown peer action.'); }
                $route = "peers/$domain/$action"; break;
            case 'decision':
                $id = Validation::uuid(Json::object(['id' => trim((string) ($input['request_id'] ?? ''))]), 'id'); $decision = (string) ($input['decision'] ?? '');
                if (!in_array($decision, ['accept', 'reject'], true)) { throw new \RuntimeException('Unknown decision.'); }
                if ($decision === 'accept') { $payload->agreement_id = trim((string) ($input['agreement_id'] ?? '')); } $route = "negotiations/$domain/$id/$decision"; break;
            case 'request':
                $action = (string) ($input['request_action'] ?? ''); if (!in_array($action, ['start', 'confirm', 'cancel', 'resolve'], true)) { throw new \RuntimeException('Unknown request action.'); } $route = "requests/$domain/$action"; break;
            case 'recover': case 'replace':
                $id = Validation::uuid(Json::object(['id' => trim((string) ($input['operation_id'] ?? ''))]), 'id'); $route = "outbox/$domain/$id/$operation";
                if ($operation === 'replace') { $payload->pre_admission_rejection = !empty($input['pre_admission_rejection']); $payload->operation = Json::parse((string) ($input['replacement'] ?? '{}')); } break;
            case 'skip': $payload->operation = 'skip'; $payload->comment_id = trim((string) ($input['comment_id'] ?? '')); $route = "outbox/$domain"; break;
            case 'block': $payload->domain = $domain; $payload->author_id = (string) ($input['author_id'] ?? ''); $payload->blocked = !empty($input['blocked']); $route = 'blocks'; break;
            default: throw new \RuntimeException('Unknown ONCF administration action.');
        }
        $this->plugin->internal($route, $payload);
        if ($operation === 'peer' && ($input['peer_action'] ?? '') === 'enable-outgoing' && Settings::get()['share_existing']) { update_option('oncf_backfill_cursor', 0, false); }
    }
}
