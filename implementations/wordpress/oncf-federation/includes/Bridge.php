<?php
declare(strict_types=1);
namespace ONCF\WordPress;

use ONCF\WordPress\Protocol\{Admin, Json, Store, Validation};

/** Durable origin exports and replayable WordPress projections never relay imported comments. */
final class Bridge
{
    private bool $syncing = false;
    private array $projecting = [];
    private array $deleting = [];
    public function __construct(private Plugin $plugin) {}
    public function register(): void {
        add_action('wp_insert_comment', fn(int $id) => $this->captureSafe($id), 30);
        add_action('comment_post', fn(int $id) => $this->captureSafe($id), 30);
        add_action('edit_comment', function (int $id, array $data = []): void {
            if ($this->syncing) { return; }
            // wp_update_comment can explicitly retain a filtered hold without
            // changing status. Keep that successful local moderation decision.
            if (get_comment_meta($id, '_oncf_remote_id', true)) { $this->suppress($id, (string) ($data['comment_approved'] ?? get_comment($id)?->comment_approved) !== '1'); }
            else { $this->captureSafe($id); }
        }, 30, 2);
        add_action('transition_comment_status', function (string $new, string $old, \WP_Comment $comment): void {
            if ($this->syncing) { return; }
            if (get_comment_meta((int) $comment->comment_ID, '_oncf_remote_id', true)) { $this->suppress((int) $comment->comment_ID, $new !== 'approved'); }
            else { $this->captureSafe((int) $comment->comment_ID); }
        }, 30, 3);
        add_action('delete_comment', function (int $id): void {
            if ($this->syncing) { return; }
            // Core removes metadata before the native row. Metadata hooks must
            // not recreate an export while that row still appears approved.
            $this->deleting[$id] = true;
            if (get_comment_meta($id, '_oncf_remote_id', true)) { $this->suppress($id, true); }
            else { $this->withdraw($id); }
        }, 0);
        foreach (['added_comment_meta', 'updated_comment_meta', 'deleted_comment_meta'] as $hook) {
            add_action($hook, function (mixed $mid, int $id, string $key): void { if (in_array($key, ['ONCF_upvotes', 'ONCF_downvotes', 'ONCF_language'], true)) { $this->captureSafe($id); } }, 20, 3);
        }
        add_filter('comment_text', [$this, 'render'], PHP_INT_MAX, 2);
        add_filter('get_comment_author_link', [$this, 'author'], PHP_INT_MAX, 3);
        add_filter('get_avatar', function (string $html, mixed $comment): string { return $comment instanceof \WP_Comment && get_comment_meta((int) $comment->comment_ID, '_oncf_remote_id', true) ? '' : $html; }, 20, 2);
    }
    public function publicPost(\WP_Post $post): bool { return $post->post_status === 'publish' && $post->post_password === '' && in_array($post->post_type, Settings::get()['post_types'], true); }
    public function newsURL(int $postId): string {
        $raw = trim((string) get_post_meta($postId, 'ONFC_news_url', true));
        return Validation::newsUrl($raw !== '' ? $raw : (string) get_permalink($postId));
    }
    public function indexPost(int $id): void {
        global $wpdb;
        $post = get_post($id); $table = $wpdb->prefix . 'oncf_articles';
        if (!$post || !$this->publicPost($post)) { $wpdb->delete($table, ['post_id' => $id]); return; }
        try { $url = $this->newsURL($id); $wpdb->replace($table, ['post_id' => $id, 'url_hash' => hash('sha256', $url), 'news_url' => $url]); }
        catch (\Throwable) { $wpdb->delete($table, ['post_id' => $id]); }
    }
    public function indexBatch(): void {
        global $wpdb;
        $cursor = (int) get_option('oncf_index_cursor', 0);
        if ($cursor === -1) { return; }
        $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID>%d AND post_type IN ('post','page') ORDER BY ID LIMIT 100", $cursor));
        foreach ($ids as $id) { $this->indexPost((int) $id); $cursor = (int) $id; }
        update_option('oncf_index_cursor', count($ids) < 100 ? -1 : $cursor, false);
    }
    public function backfill(): void {
        global $wpdb;
        $cursor = get_option('oncf_backfill_cursor', false);
        if ($cursor === false) { return; }
        $ids = $wpdb->get_col($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_ID>%d AND comment_approved='1' ORDER BY comment_ID LIMIT 50", (int) $cursor));
        foreach ($ids as $id) { $this->captureSafe((int) $id); $cursor = (int) $id; }
        if (count($ids) < 50) { delete_option('oncf_backfill_cursor'); } else { update_option('oncf_backfill_cursor', $cursor, false); }
    }
    public function captureSafe(int $id): void {
        if ($this->syncing || isset($this->deleting[$id])) { return; }
        if (!Settings::get()['enabled']) { $this->rememberDirty($id); return; }
        try { $this->capture($id); delete_comment_meta($id, '_oncf_export_error'); }
        catch (\Throwable $e) { update_comment_meta($id, '_oncf_export_error', $e instanceof \ONCF\WordPress\Protocol\ProtocolError ? $e->protocolCode : 'Comment export could not be queued.'); }
    }
    public function capture(int $id): void {
        if (isset($this->deleting[$id])) { return; }
        $comment = get_comment($id);
        if (!$comment || get_comment_meta($id, '_oncf_remote_id', true) || preg_match('~\AONCF/[a-f0-9]{64}\z~', $comment->comment_agent) || !in_array($comment->comment_type, ['', 'comment'], true)) { return; }
        $post = get_post((int) $comment->comment_post_ID);
        if ((string) $comment->comment_approved !== '1' || !$post || !$this->publicPost($post)) { $this->withdraw($id); return; }
        $parentId = (int) $comment->comment_parent;
        if ($parentId && get_comment_meta($parentId, '_oncf_remote_id', true)) {
            update_comment_meta($id, '_oncf_export_error', 'Replies to comments from another origin remain local.'); return;
        }
        if ($parentId && $parentId !== $id) { $this->capture($parentId); }
        $app = $this->plugin->engine();
        $news = $this->newsURL((int) $comment->comment_post_ID);
        $content = html_entity_decode(wp_strip_all_tags($comment->comment_content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $language = (string) get_comment_meta($id, 'ONCF_language', true) ?: Settings::get()['languages'][0];
        $authorKey = $comment->user_id ? 'user:' . $comment->user_id : 'guest:' . (strtolower(trim($comment->comment_author_email)) ?: 'comment:' . $id);
        $author = hash_hmac('sha256', $authorKey, (string) get_option('oncf_author_salt'));
        $published = get_comment_date('Y-m-d\TH:i:s\Z', $comment);
        if ($comment->comment_date_gmt && $comment->comment_date_gmt !== '0000-00-00 00:00:00') { $published = gmdate('Y-m-d\TH:i:s\Z', strtotime($comment->comment_date_gmt . ' UTC')); }
        $mutable = Json::object(['content' => $content, 'language' => $language, 'comment_url' => (string) get_comment_link($comment)]);
        $attachments = apply_filters('oncf_comment_attachments', [], $comment);
        foreach (['images', 'videos', 'links'] as $name) { if (is_array($attachments) && array_key_exists($name, $attachments)) { $mutable->{$name} = Json::parse(wp_json_encode($attachments[$name])); } }
        $votes = new \stdClass();
        foreach (['upvotes', 'downvotes'] as $name) {
            $value = get_comment_meta($id, 'ONCF_' . $name, true);
            if ($value !== '') { if (!ctype_digit((string) $value) || (float) $value > 9007199254740991) { throw new \RuntimeException('Vote totals must be nonnegative safe integers.'); } $votes->{$name} = (int) $value; }
        }
        $app->store->transaction(function (object $state) use ($app, $id, $comment, $parentId, $news, $author, $published, $mutable, $votes): void {
            $entries = Store::section($state, 'wp_exports'); $entry = $entries->{(string) $id} ?? null;
            if (!$entry || ($entry->deleted ?? false)) {
                $originId = Validation::newUuid() . '@' . $app->config->domain;
                $base = Json::object(['id' => $originId, 'original_domain' => $app->config->domain, 'news_url' => $news, 'author_id' => $author,
                    'author_name' => $comment->comment_author, 'published_at' => $published, 'bot' => false]);
                if ($parentId) {
                    $parent = $entries->{(string) $parentId} ?? null;
                    if (!$parent || ($parent->deleted ?? false)) { throw new \RuntimeException('The local reply parent is not available for federation.'); }
                    $base->in_reply_to = $parent->id;
                }
                $entry = Json::object(['id' => $originId, 'post_id' => (int) $comment->comment_post_ID, 'base' => $base, 'destinations' => new \stdClass()]);
                $entries->{(string) $id} = $entry;
            }
            $full = Json::copy($entry->base);
            foreach ([$mutable, $votes] as $part) { foreach ($part as $name => $value) { $full->{$name} = $value; } }
            Validation::comment($full, true, '', $app->config->domain);
            $contentHash = hash('sha256', Json::canonical($mutable)); $votesHash = hash('sha256', Json::canonical($votes));
            foreach (Store::section($state, 'peers') as $domain => $peer) {
                if (!$app->peers->authorized($peer)) { continue; }
                $destination = $entry->destinations->{$domain} ?? null;
                if (!$destination) {
                    $body = Admin::base('create'); $body->comment_id = $entry->id; $body->comment = Json::copy($full);
                    $app->outbox->enqueue($state, $domain, $body, 'federation');
                } else {
                    if ($destination->content !== $contentHash) {
                        $body = Admin::base('update'); $body->comment_id = $entry->id; $body->update_type = 'content';
                        $body->comment = Json::copy($mutable); $body->comment->id = $entry->id; $body->comment->updated_at = $app->clock->timestamp();
                        $app->outbox->enqueue($state, $domain, $body, 'updates');
                    }
                    if ($destination->votes !== $votesHash && count(get_object_vars($votes))) {
                        $body = Admin::base('update'); $body->comment_id = $entry->id; $body->update_type = 'votes'; $body->comment = Json::copy($votes); $body->comment->id = $entry->id;
                        $app->outbox->enqueue($state, $domain, $body, 'updates');
                    }
                }
                $entry->destinations->{$domain} = Json::object(['content' => $contentHash, 'votes' => $votesHash]);
            }
        });
    }
    public function withdraw(int $id): void {
        if ($this->syncing) { return; }
        if (!Settings::get()['enabled']) { $this->rememberDirty($id); return; }
        $app = $this->plugin->engine();
        $app->store->transaction(function (object $state) use ($app, $id): void {
            $entries = Store::section($state, 'wp_exports'); $entry = $entries->{(string) $id} ?? null;
            if (!$entry || ($entry->deleted ?? false)) { return; }
            foreach ($entry->destinations as $domain => $_) { $body = Admin::base('delete'); $body->comment_id = $entry->id; $app->outbox->enqueue($state, $domain, $body, 'deletions'); }
            $entries->{(string) $id} = Json::object(['id' => $entry->id, 'post_id' => $entry->post_id, 'deleted' => true]);
        });
    }
    public function withdrawPost(int $id): void {
        if (!Settings::get()['enabled']) {
            global $wpdb;
            $ids = $wpdb->get_col($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID=%d", $id));
            foreach ($ids as $commentId) { $this->rememberDirty((int) $commentId); }
            return;
        }
        $ids = $this->plugin->engine()->store->transaction(static function (object $state) use ($id): array {
            $ids = []; foreach (Store::section($state, 'wp_exports') as $key => $entry) { if (($entry->post_id ?? 0) === $id && !($entry->deleted ?? false)) { $ids[] = (int) $key; } } return $ids;
        });
        foreach ($ids as $commentId) { $this->withdraw($commentId); }
    }
    private function suppress(int $commentId, bool $suppressed): void {
        global $wpdb; $wpdb->update($wpdb->prefix . 'oncf_projection', ['suppressed' => $suppressed ? 1 : 0], ['comment_id' => $commentId]);
    }
    private function rememberDirty(int $id): void {
        (new Store('wordpress'))->transaction(static function (object $state) use ($id): void {
            if (isset($state->wp_exports->{(string) $id})) { Store::section($state, 'wp_dirty')->{(string) $id} = true; }
        });
    }
    public function reconcileDirty(): void {
        $store = $this->plugin->engine()->store;
        $ids = $store->transaction(static fn(object $state): array => array_slice(array_keys(get_object_vars(Store::section($state, 'wp_dirty'))), 0, 50));
        foreach ($ids as $id) {
            try {
                if (get_comment((int) $id)) { $this->capture((int) $id); } else { $this->withdraw((int) $id); }
                $store->transaction(static function (object $state) use ($id): void { unset(Store::section($state, 'wp_dirty')->{(string) $id}); });
            } catch (\Throwable) { /* Retain the journal entry for a later pass. */ }
        }
    }
    public function project(): void {
        global $wpdb; $app = $this->plugin->engine();
        $state = $app->store->transaction(static fn(object $state): object => Json::copy($state));
        $this->syncing = true;
        $this->projecting = [];
        try {
            $comments = get_object_vars(Store::section($state, 'comments'));
            uasort($comments, static fn(object $a, object $b): int => strcmp($a->published_at, $b->published_at));
            $offset = (int) get_option('oncf_projection_offset', 0);
            if ($offset >= count($comments)) { $offset = 0; }
            $page = array_slice($comments, $offset, 100, true);
            update_option('oncf_projection_offset', $offset + count($page), false);
            foreach ($page as $id => $comment) {
                $hash = hash('sha256', Validation::newsUrl($comment->news_url));
                $posts = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->prefix}oncf_articles WHERE url_hash=%s ORDER BY post_id", $hash));
                foreach ($posts as $postId) {
                    $post = get_post((int) $postId); if (!$post || !$this->publicPost($post) || $this->newsURL((int) $postId) !== Validation::newsUrl($comment->news_url)) { continue; }
                    $this->projectOne($id, $comment, (int) $postId, $state);
                }
            }
            foreach ($wpdb->get_results("SELECT * FROM {$wpdb->prefix}oncf_projection") as $row) {
                if (($state->streams->{$row->remote_id}->deleted ?? false)) { $this->tombstone((int) $row->comment_id); }
                elseif (!(int) $row->suppressed && get_comment((int) $row->comment_id)) {
                    $post = get_post((int) $row->post_id); $matches = false;
                    try { $matches = $post && $this->publicPost($post) && isset($state->comments->{$row->remote_id}) && Settings::acceptsImportedLanguage($state->comments->{$row->remote_id}->language) && $this->newsURL((int) $row->post_id) === Validation::newsUrl($state->comments->{$row->remote_id}->news_url); } catch (\Throwable) {}
                    if (!$matches) { wp_set_comment_status((int) $row->comment_id, 'hold'); }
                }
            }
        } finally { $this->syncing = false; }
    }
    private function projectOne(string $id, object $comment, int $postId, object $state): int {
        global $wpdb;
        $table = $wpdb->prefix . 'oncf_projection'; $hash = hash('sha256', $id);
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE remote_hash=%s AND post_id=%d", $hash, $postId));
        if ($row && (int) $row->suppressed) { return (int) $row->comment_id; }
        if (!Settings::acceptsImportedLanguage($comment->language)) {
            // The full stream remains in protocol state. Do not create native
            // comments for excluded languages or erase a moderator's decision.
            if ($row && ($native = get_comment((int) $row->comment_id)) && (string) $native->comment_approved === '1') { wp_set_comment_status((int) $row->comment_id, 'hold'); }
            return $row ? (int) $row->comment_id : 0;
        }
        $fingerprint = hash('sha256', Json::canonical($comment));
        $blocked = $state->blocks->{$comment->original_domain . '|' . $comment->author_id} ?? false;
        $this->projecting[$id . '|' . $postId] = true;
        $parent = 0;
        if (isset($comment->in_reply_to)) {
            $parentHash = hash('sha256', $comment->in_reply_to);
            $parent = (int) $wpdb->get_var($wpdb->prepare("SELECT comment_id FROM $table WHERE remote_hash=%s AND post_id=%d", $parentHash, $postId));
            if (!isset($this->projecting[$comment->in_reply_to . '|' . $postId]) && isset($state->comments->{$comment->in_reply_to})) { $parent = $this->projectOne($comment->in_reply_to, $state->comments->{$comment->in_reply_to}, $postId, $state); }
            if (!$parent && ($state->streams->{$comment->in_reply_to}->deleted ?? false)) { $parent = $this->placeholder($comment->in_reply_to, $postId); }
            $parentComment = $state->comments->{$comment->in_reply_to} ?? null;
            if (($parentComment && !Settings::acceptsImportedLanguage($parentComment->language)) || ($parent && (string) get_comment($parent)?->comment_approved !== '1')) { $parent = 0; }
        }
        if ($row && $row->fingerprint === $fingerprint && ($native = get_comment((int) $row->comment_id)) && (string) $native->comment_approved === ($blocked ? 'spam' : '1') && (int) $native->comment_parent === $parent) { return (int) $row->comment_id; }
        $blocked = $state->blocks->{$comment->original_domain . '|' . $comment->author_id} ?? false;
        $agent = 'ONCF/' . $hash;
        $existing = $row ? (int) $row->comment_id : (int) $wpdb->get_var($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID=%d AND comment_agent=%s ORDER BY comment_ID LIMIT 1", $postId, $agent));
        if ($existing === $parent) { $parent = 0; }
        $data = ['comment_post_ID' => $postId, 'comment_parent' => $parent, 'comment_author' => $this->nativePreview($comment->author_name, 255),
            'comment_author_email' => '', 'comment_author_IP' => '', 'comment_author_url' => '', 'user_id' => 0,
            'comment_content' => $this->nativePreview($comment->content, 65535), 'comment_type' => 'comment', 'comment_approved' => $blocked ? 'spam' : '1', 'comment_agent' => $agent,
            'comment_date_gmt' => gmdate('Y-m-d H:i:s', strtotime($comment->published_at)), 'comment_date' => get_date_from_gmt(gmdate('Y-m-d H:i:s', strtotime($comment->published_at)))];
        if ($existing && get_comment($existing)) { $data['comment_ID'] = $existing; $result = wp_update_comment(wp_slash($data), true); $local = $existing; }
        else { $local = (int) wp_insert_comment(wp_slash($data)); $result = $local; }
        // wp_update_comment returns zero for a successful, unchanged native row
        // (for example a vote-only update). Metadata still needs to be refreshed.
        if (is_wp_error($result) || $result === false || !$local || ($result === 0 && !get_comment($local))) { throw new \RuntimeException('Cannot project a federated comment into WordPress.'); }
        foreach (['_oncf_remote_id' => $id, '_oncf_origin' => $comment->original_domain, '_oncf_author_id' => $comment->author_id, '_oncf_payload' => Json::encode($comment)] as $key => $value) { update_comment_meta($local, $key, wp_slash($value)); }
        $wpdb->replace($table, ['remote_hash' => $hash, 'post_id' => $postId, 'remote_id' => $id, 'comment_id' => $local, 'fingerprint' => $fingerprint, 'suppressed' => 0]);
        return $local;
    }
    private function nativePreview(string $value, int $byteLimit): string {
        // MySQL TINYTEXT/TEXT limits bytes, while ONCF limits Unicode scalar values.
        // The complete validated values stay in payload metadata and drive rendering.
        $escaped = esc_html($value);
        if (strlen($escaped) <= $byteLimit) { return $escaped; }
        $preview = mb_strcut($escaped, 0, $byteLimit - 3, 'UTF-8');
        $preview = preg_replace('/&(?:#[0-9]*|#x[0-9a-f]*|[a-z]*)$/i', '', $preview);
        return $preview . '...';
    }
    private function placeholder(string $id, int $postId): int {
        global $wpdb;
        $hash = hash('sha256', $id); $agent = 'ONCF/' . $hash;
        $local = (int) $wpdb->get_var($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID=%d AND comment_agent=%s LIMIT 1", $postId, $agent));
        if (!$local) { $local = (int) wp_insert_comment(['comment_post_ID' => $postId, 'comment_content' => 'Original comment deleted.', 'comment_author' => 'Deleted comment', 'comment_approved' => 1, 'comment_agent' => $agent]); }
        update_comment_meta($local, '_oncf_remote_id', $id); update_comment_meta($local, '_oncf_tombstone', 1);
        $wpdb->replace($wpdb->prefix . 'oncf_projection', ['remote_hash' => $hash, 'post_id' => $postId, 'remote_id' => $id, 'comment_id' => $local, 'fingerprint' => '', 'suppressed' => 0]);
        return $local;
    }
    private function tombstone(int $id): void {
        if (!$id || !get_comment($id) || get_comment_meta($id, '_oncf_tombstone', true)) { return; }
        wp_update_comment(['comment_ID' => $id, 'comment_author' => 'Deleted comment', 'comment_content' => 'Original comment deleted.', 'comment_author_email' => '', 'comment_author_url' => '', 'comment_author_IP' => '', 'user_id' => 0]);
        foreach (['_oncf_payload', '_oncf_origin', '_oncf_author_id'] as $key) { delete_comment_meta($id, $key); }
        update_comment_meta($id, '_oncf_tombstone', 1);
    }
    public function author(string $html, mixed $author, int $id): string {
        if (!get_comment_meta($id, '_oncf_remote_id', true)) { return $html; }
        if (get_comment_meta($id, '_oncf_tombstone', true)) { return 'Deleted comment'; }
        try { $payload = Json::parse((string) get_comment_meta($id, '_oncf_payload', true)); $author = $payload->author_name; } catch (\Throwable) { $author = html_entity_decode((string) $author, ENT_QUOTES, 'UTF-8'); }
        return esc_html((string) $author . ' · ' . (string) get_comment_meta($id, '_oncf_origin', true));
    }
    public function render(string $text, mixed $comment): string {
        if (!$comment instanceof \WP_Comment || !get_comment_meta((int) $comment->comment_ID, '_oncf_remote_id', true)) { return $text; }
        $id = (int) $comment->comment_ID;
        if (get_comment_meta($id, '_oncf_tombstone', true)) { return '<em>Original comment deleted.</em>'; }
        try { $payload = Json::parse((string) get_comment_meta($id, '_oncf_payload', true)); } catch (\Throwable) { return esc_html($comment->comment_content); }
        if (!Settings::acceptsImportedLanguage($payload->language)) { return ''; }
        $html = nl2br(esc_html($payload->content));
        $links = $this->plugin->engine()->store->transaction(static fn(object $state): object => Json::copy(Store::entry($state, 'peers', $payload->original_domain)->links ?? new \stdClass()));
        $items = [esc_html('Originally published by ' . $payload->author_name . ' on ' . $payload->original_domain)];
        if (($links->links_to_original_comment ?? false) && isset($payload->comment_url)) { $items[] = '<a rel="external nofollow ugc noopener" href="' . esc_url($payload->comment_url) . '">Original comment</a>'; }
        if ($links->links_to_original_website ?? false) { $items[] = '<a rel="external nofollow ugc noopener" href="' . esc_url('https://' . $payload->original_domain . '/') . '">Original website</a>'; }
        foreach (['images' => 'Image', 'videos' => 'Video', 'links' => 'Link'] as $field => $label) {
            if (!Settings::get()['capabilities']['supports_' . $field]) { continue; }
            foreach ($payload->{$field} ?? [] as $media) { $items[] = '<a rel="external nofollow ugc noopener" href="' . esc_url($media->url) . '">' . esc_html($media->title ?? $media->alt ?? $label) . '</a>'; }
        }
        foreach (['upvotes' => 'Origin upvotes', 'downvotes' => 'Origin downvotes'] as $field => $label) { if (isset($payload->{$field})) { $items[] = esc_html($label . ': ' . $payload->{$field}); } }
        return $html . ($items ? '<p class="oncf-attribution">' . implode(' · ', $items) . '</p>' : '');
    }
}
