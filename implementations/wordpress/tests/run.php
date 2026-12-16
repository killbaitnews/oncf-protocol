<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
// The independent engine snapshot is syntax-compatible with PHP 8.2; its CLI gate targets 8.6.
spl_autoload_register(static function (string $class): void { if (str_starts_with($class, 'Oncf\\')) { require dirname(__DIR__, 2) . '/php/src/' . substr($class, 5) . '.php'; } });
if (!function_exists('array_any')) { function array_any(array $values, callable $predicate): bool { foreach ($values as $key => $value) { if ($predicate($value, $key)) { return true; } } return false; } }

use ONCF\WordPress\{Backoffice, Plugin, Settings};
use ONCF\WordPress\Protocol\{Application, Config, Crypto, HttpRequest, HttpResponse, Json, Store, Transport, Validation};

$tests = []; $passed = 0;
function test(string $name, callable $action): void { global $tests; $tests[$name] = $action; }
function eq(mixed $actual, mixed $expected): void { if (Json::encode($actual) !== Json::encode($expected)) { throw new RuntimeException('Expected ' . Json::encode($expected) . ', received ' . Json::encode($actual)); } }
function ok(bool $value, string $message): void { if (!$value) { throw new RuntimeException($message); } }
function state(): object { return Plugin::instance()->engine()->store->transaction(static fn(object $s): object => Json::copy($s)); }
function admin(string $route, object $data): object { return Plugin::instance()->internal($route, $data); }
function post(string $url = '', string $type = 'post', string $status = 'publish'): int {
    $id = wp_insert_post(['post_type' => $type, 'post_status' => $status, 'post_title' => 'ONCF test ' . wp_generate_uuid4(), 'post_content' => 'Article body.'], true);
    if (is_wp_error($id)) { throw new RuntimeException($id->get_error_message()); }
    if ($url !== '') { update_post_meta($id, 'ONFC_news_url', $url); } return $id;
}
function local(int $postId, string $text = 'Local comment', int $parent = 0, int $approved = 1): int {
    return (int) wp_insert_comment(['comment_post_ID' => $postId, 'comment_content' => $text, 'comment_author' => 'Local Author', 'comment_author_email' => 'never-export@example.invalid', 'comment_approved' => $approved, 'comment_parent' => $parent]);
}
function imported(string $id, int $postId): int { global $wpdb; return (int) $wpdb->get_var($wpdb->prepare("SELECT comment_id FROM {$wpdb->prefix}oncf_projection WHERE remote_hash=%s AND post_id=%d", hash('sha256', $id), $postId)); }

$settings = Settings::get(); $settings['enabled'] = true; update_option(Settings::OPTION, $settings, false); Plugin::instance()->resetEngine();
$peer = null; $plugin = Plugin::instance();
add_filter('oncf_transport', static function () use (&$peer): Transport {
    return new class($peer) implements Transport {
        public function __construct(private mixed $peer) {}
        public function exchange(string $method, string $url, array $headers, ?string $body): HttpResponse {
            if (!$this->peer) { throw new RuntimeException('Test peer is not ready.'); }
            $response = $this->peer->handle(new \Oncf\HttpRequest($method, parse_url($url, PHP_URL_PATH), $headers, $body ?? '', '198.51.100.10'));
            return new HttpResponse($response->status, $response->headers, $response->body);
        }
    };
});
$peerConfig = new \Oncf\Config(); $peerConfig->domain = 'peer.example'; $peerConfig->database = dirname(ABSPATH) . '/peer-' . wp_generate_uuid4() . '.sqlite';
$peer = new \Oncf\Application($peerConfig, null, new class implements \Oncf\Transport {
    public function exchange(string $method, string $url, array $headers, ?string $body): \Oncf\HttpResponse {
        $response = Plugin::instance()->engine()->gateway->handle(new HttpRequest($method, parse_url($url, PHP_URL_PATH), $headers, $body ?? '', '198.51.100.10'));
        return new \Oncf\HttpResponse($response->status, $response->headers, $response->body);
    }
});
$plugin->resetEngine(); $agreement = Validation::newUuid(); $relationship = Validation::newUuid();
$rule = Json::object(['agreement_id' => $agreement, 'links' => Json::object(array_fill_keys(Config::LINKS, false)), 'source_ips' => [], 'ip_scope' => []]);
admin('peers/peer.example/rules', $rule); admin('peers/peer.example/activate', Json::object(['agreement_id' => $agreement, 'relationship_id' => $relationship]));
$peer->store->transaction(static function (object $s) use ($peer, $agreement, $relationship, $rule): void { $peer->peers->rules($s, 'wordpress.example', $rule); $peer->peers->activate($s, 'wordpress.example', $relationship, $agreement, true); });
admin('peers/peer.example/enable-outgoing', new stdClass());

function remote(string $news, string $content = 'Remote plain text', ?string $reply = null): object {
    $id = Validation::newUuid() . '@peer.example'; $comment = Json::object(['id' => $id, 'original_domain' => 'peer.example', 'news_url' => $news, 'author_id' => 'remote-opaque', 'author_name' => 'Remote Author', 'content' => $content, 'published_at' => gmdate('Y-m-d\TH:i:s\Z'), 'language' => 'en']);
    if ($reply) { $comment->in_reply_to = $reply; }
    return Json::object(['protocol_version' => Config::VERSION, 'operation' => 'create', 'operation_id' => Validation::newUuid(), 'sequence' => 1, 'comment_id' => $id, 'comment' => $comment]);
}
function receive(object $operation, string $endpoint = 'federation'): object { global $peer; $result = $peer->client->send('wordpress.example', $endpoint, $operation); ok($result->http < 300, 'Peer delivery failed: ' . Json::encode($result->body)); return $result->body; }
function importPolicy(string $mode, array $languages, bool $unknown, callable $action): void {
    $previous = Settings::get(); $settings = $previous; $settings['import_language_mode'] = $mode; $settings['import_languages'] = $languages; $settings['import_unknown_language'] = $unknown;
    update_option(Settings::OPTION, $settings, false);
    try { $action(); } finally { update_option(Settings::OPTION, $previous, false); }
}
function settingsInput(): array {
    $input = Settings::get(); foreach (['contacts', 'languages', 'proxies', 'keys'] as $name) { $input[$name] = wp_json_encode($input[$name]); }
    return $input;
}
function contentUpdate(object $create, int $sequence, string $language, string $content): object {
    return Json::object(['protocol_version' => Config::VERSION, 'operation' => 'update', 'operation_id' => Validation::newUuid(), 'comment_id' => $create->comment_id,
        'sequence' => $sequence, 'update_type' => 'content', 'comment' => Json::object(['id' => $create->comment_id, 'content' => $content, 'language' => $language, 'updated_at' => gmdate('Y-m-d\TH:i:s\Z')])]);
}

test('Imported language defaults use the WordPress base language on new and upgraded settings', static function (): void {
    $locale = static fn(): string => 'es_ES'; add_filter('locale', $locale);
    $previous = get_option(Settings::OPTION);
    try {
        $defaults = Settings::defaults(); eq($defaults['import_language_mode'], 'selected'); eq($defaults['import_languages'], ['es']); eq($defaults['import_unknown_language'], false);
        $legacy = $previous; unset($legacy['import_language_mode'], $legacy['import_languages'], $legacy['import_unknown_language']); update_option(Settings::OPTION, $legacy, false);
        eq(Settings::get()['import_languages'], ['es']); ok(Settings::acceptsImportedLanguage('es-MX') && Settings::acceptsImportedLanguage('es-ES'), 'Spanish regional comments did not share the WordPress base-language default.');
    } finally { remove_filter('locale', $locale); update_option(Settings::OPTION, $previous, false); }
});

test('Imported language matching groups regions and scripts and offers all languages', static function (): void {
    importPolicy('selected', ['es', 'zh'], false, static function (): void {
        foreach (['es', 'es-ES', 'es-MX', 'ES-ar', 'zh-Hans-CN', 'zh-Hant-TW'] as $language) { ok(Settings::acceptsImportedLanguage($language), 'A selected base language was excluded: ' . $language); }
        foreach (['en', 'fr-FR', 'und', 'und-Latn', 'x-private'] as $language) { ok(!Settings::acceptsImportedLanguage($language), 'An unselected language was displayed: ' . $language); }
        $options = Settings::importLanguageOptions(); ok(isset($options['es']) && isset($options['zh']), 'Base language choices are missing.');
        foreach (array_keys($options) as $code) { ok(!str_contains($code, '-') && !str_contains($code, '_'), 'Regional variants appeared as separate choices.'); }
    });
    importPolicy('all', [], false, static function (): void { foreach (['en-US', 'es-MX', 'und', 'x-private'] as $language) { ok(Settings::acceptsImportedLanguage($language), 'All languages excluded a valid language.'); } });
    importPolicy('selected', [], true, static function (): void { ok(Settings::acceptsImportedLanguage('und') && Settings::acceptsImportedLanguage('x-private') && !Settings::acceptsImportedLanguage('en'), 'Unknown-language selection is incorrect.'); });
});

test('Imported language settings validate base-only selection and preserve advertised languages', static function (): void {
    $input = settingsInput(); $input['import_language_mode'] = 'selected'; $input['import_languages'] = ['es', 'es', 'en']; $input['import_unknown_language'] = false;
    $parsed = Settings::parse($input); eq($parsed['import_languages'], ['es', 'en']); eq($parsed['languages'], Settings::get()['languages']);
    foreach ([['mode' => 'invalid', 'codes' => ['es']], ['mode' => 'selected', 'codes' => []], ['mode' => 'selected', 'codes' => ['es-ES']], ['mode' => 'selected', 'codes' => ['und']], ['mode' => 'selected', 'codes' => 'es']] as $invalid) {
        $candidate = $input; $candidate['import_language_mode'] = $invalid['mode']; $candidate['import_languages'] = $invalid['codes'];
        try { Settings::parse($candidate); throw new LogicException('Invalid imported-language settings were accepted.'); } catch (RuntimeException) {}
    }
    $input['import_language_mode'] = 'all'; $input['import_languages'] = []; eq(Settings::parse($input)['import_language_mode'], 'all');
    $input['import_language_mode'] = 'selected'; $input['import_unknown_language'] = true; eq(Settings::parse($input)['import_languages'], []);
});

test('Language filtering accepts signed operations without creating excluded native comments', static function () use ($plugin): void {
    importPolicy('selected', ['es'], false, static function () use ($plugin): void {
        $post = post('https://news.example/language-filter'); $exports = count(get_object_vars(state()->wp_exports ?? new stdClass()));
        foreach (['en', 'es-ES', 'es-MX', 'und'] as $language) {
            $op = remote('https://news.example/language-filter'); $op->comment->language = $language;
            eq(receive($op)->code, 'success'); $plugin->bridge->project();
            ok(isset(state()->comments->{$op->comment_id}), 'Filtering rejected the protocol comment.');
            eq(imported($op->comment_id, $post) > 0, str_starts_with($language, 'es'));
        }
        eq(count(get_object_vars(state()->wp_exports ?? new stdClass())), $exports);
    });
});

test('Filter changes hide and restore existing projections without duplicates or relays', static function () use ($plugin): void {
    importPolicy('all', [], false, static function () use ($plugin): void {
        $post = post('https://news.example/language-restore'); $op = remote('https://news.example/language-restore'); receive($op); $plugin->bridge->project(); $id = imported($op->comment_id, $post);
        $outbox = count(get_object_vars(state()->outbox));
        importPolicy('selected', ['es'], false, static function () use ($plugin, $op, $id): void {
            eq($plugin->bridge->render('', get_comment($id)), ''); $plugin->bridge->project(); eq(get_comment($id)->comment_approved, '0');
            receive(contentUpdate($op, 2, 'en-GB', 'Edited while hidden'), 'updates'); $plugin->bridge->project(); eq(get_comment($id)->comment_approved, '0');
        });
        $plugin->bridge->project(); eq(imported($op->comment_id, $post), $id); eq(get_comment($id)->comment_approved, '1'); eq(get_comment($id)->comment_content, 'Edited while hidden');
        eq(count(get_object_vars(state()->outbox)), $outbox);
    });
});

test('A remote language edit changes eligibility without losing its protocol stream', static function () use ($plugin): void {
    importPolicy('selected', ['es'], false, static function () use ($plugin): void {
        $post = post('https://news.example/language-edit'); $op = remote('https://news.example/language-edit'); receive($op); $plugin->bridge->project(); eq(imported($op->comment_id, $post), 0);
        receive(contentUpdate($op, 2, 'es-MX', 'Spanish content'), 'updates'); $plugin->bridge->project(); $id = imported($op->comment_id, $post); ok($id > 0, 'An eligible edited stream did not project.'); eq(get_comment($id)->comment_approved, '1');
        receive(contentUpdate($op, 3, 'en-US', 'English content'), 'updates'); $plugin->bridge->project(); eq(get_comment($id)->comment_approved, '0'); eq(state()->streams->{$op->comment_id}->watermark, 3);
    });
});

test('Filtered streams and hidden native comments still process permanent deletions', static function () use ($plugin): void {
    importPolicy('all', [], false, static function () use ($plugin): void {
        $post = post('https://news.example/language-delete'); $old = remote('https://news.example/language-delete'); receive($old); $plugin->bridge->project(); $id = imported($old->comment_id, $post);
        importPolicy('selected', ['es'], false, static function () use ($plugin, $old, $post, $id): void {
            $fresh = remote('https://news.example/language-delete'); receive($fresh); $plugin->bridge->project(); eq(imported($fresh->comment_id, $post), 0);
            foreach ([$old, $fresh] as $op) {
                $delete = Json::object(['protocol_version' => Config::VERSION, 'operation' => 'delete', 'operation_id' => Validation::newUuid(), 'comment_id' => $op->comment_id, 'sequence' => 2]); receive($delete, 'deletions');
                ok(state()->streams->{$op->comment_id}->deleted, 'Filtering interfered with a permanent deletion.');
            }
            $plugin->bridge->project(); eq(get_comment($id)->comment_content, 'Original comment deleted.'); eq(get_comment_meta($id, '_oncf_payload', true), '');
        });
        $plugin->bridge->project(); eq(get_comment($id)->comment_content, 'Original comment deleted.');
    });
});

test('Visible replies under filtered parents remain visible and restore their native threading', static function () use ($plugin): void {
    importPolicy('selected', ['es'], false, static function () use ($plugin): void {
        $post = post('https://news.example/language-thread'); $parent = remote('https://news.example/language-thread'); receive($parent);
        $reply = remote('https://news.example/language-thread', 'Spanish reply', $parent->comment_id); $reply->comment->language = 'es-ES'; receive($reply); $plugin->bridge->project();
        $child = imported($reply->comment_id, $post); eq(imported($parent->comment_id, $post), 0); eq((int) get_comment($child)->comment_parent, 0); eq(get_comment($child)->comment_approved, '1');
        importPolicy('all', [], false, static function () use ($plugin, $parent, $reply, $post, $child): void {
            $plugin->bridge->project(); $nativeParent = imported($parent->comment_id, $post); ok($nativeParent > 0, 'Enabling all languages did not restore the parent.');
            eq(imported($reply->comment_id, $post), $child); eq((int) get_comment($child)->comment_parent, $nativeParent);
        });
        $plugin->bridge->project(); eq((int) get_comment($child)->comment_parent, 0);
    });
});

test('Language changes preserve local moderation and do not filter local exports', static function () use ($plugin): void {
    importPolicy('all', [], false, static function () use ($plugin): void {
        $post = post('https://news.example/language-moderation'); $op = remote('https://news.example/language-moderation'); receive($op); $plugin->bridge->project(); $id = imported($op->comment_id, $post);
        wp_set_comment_status($id, 'spam');
        $held = remote('https://news.example/language-moderation', 'Explicitly held after filtering'); receive($held); $plugin->bridge->project(); $heldId = imported($held->comment_id, $post);
        importPolicy('selected', ['es'], false, static function () use ($plugin, $post, $id, $heldId): void {
            $plugin->bridge->project(); eq(get_comment($id)->comment_approved, 'spam'); $local = local($post, 'Local English comment'); ok(isset(state()->wp_exports->{(string) $local}), 'The imported-language filter affected local exports.');
            eq(get_comment($heldId)->comment_approved, '0'); $result = wp_update_comment(['comment_ID' => $heldId, 'comment_approved' => 0], true); ok(!is_wp_error($result) && $result !== false, 'The explicit local moderation edit failed.');
        });
        $plugin->bridge->project(); eq(get_comment($id)->comment_approved, 'spam'); eq(get_comment($heldId)->comment_approved, '0');
    });
});

test('Backoffice saves language selection and schedules projection reconciliation', static function (): void {
    $previous = Settings::get();
    try {
        $input = settingsInput(); $input['operation'] = 'settings'; $input['types'] = ['post' => 1, 'page' => 1]; $input['import_language_mode'] = 'selected'; $input['import_languages'] = ['es'];
        update_option('oncf_projection_offset', 100, false); (new Backoffice(Plugin::instance()))->execute($input);
        eq(Settings::get()['import_languages'], ['es']); eq((int) get_option('oncf_projection_offset'), 0); ok(wp_next_scheduled('oncf_worker') !== false, 'Saving did not schedule a worker.');
        $_GET['tab'] = 'general'; ob_start(); (new Backoffice(Plugin::instance()))->render(); $html = ob_get_clean();
        ok(str_contains($html, 'All languages') && str_contains($html, 'Selected languages') && str_contains($html, 'Spanish (es)'), 'The imported-language controls are missing.');
        ok(!preg_match('/<option value="(?:es-|es_)/', $html), 'The UI exposes regional language variants.');
    } finally { update_option(Settings::OPTION, $previous, false); Plugin::instance()->resetEngine(); }
});

test('Exact custom field and permalink fallback for posts and pages', static function () use ($plugin): void {
    $id = post(); eq($plugin->bridge->newsURL($id), Validation::newsUrl(get_permalink($id)));
    update_post_meta($id, 'ONCF_news_url', 'https://wrong.example/ignored'); eq($plugin->bridge->newsURL($id), Validation::newsUrl(get_permalink($id)));
    update_post_meta($id, 'ONFC_news_url', 'https://NEWS.example/a/?utm_source=test&x=1#f'); eq($plugin->bridge->newsURL($id), 'https://news.example/a/?x=1');
    $page = post('https://news.example/page', 'page'); eq($plugin->bridge->newsURL($page), 'https://news.example/page');
    delete_post_meta($id, 'ONFC_news_url'); eq($plugin->bridge->newsURL($id), Validation::newsUrl(get_permalink($id)));
});
test('Editor meta registration, REST schema and authorization', static function (): void {
    $registered = get_registered_meta_keys('post', 'post'); ok(isset($registered['ONFC_news_url']), 'The exact meta key is missing.'); eq($registered['ONFC_news_url']['type'], 'string');
    wp_set_current_user(0); eq(($registered['ONFC_news_url']['auth_callback'])(false, 'ONFC_news_url', post()), false); wp_set_current_user((int) get_user_by('login', 'oncf-admin')->ID);
});
test('Approved local comments enqueue once and never export email or IP', static function () use ($plugin): void {
    $id = local(post('https://news.example/local')); $entry = state()->wp_exports->{(string) $id};
    ok(str_ends_with($entry->id, '@wordpress.example'), 'The origin ID is incorrect.');
    $before = count(get_object_vars(state()->outbox)); $plugin->bridge->capture($id); eq(count(get_object_vars(state()->outbox)), $before);
    $queue = Json::encode(state()->outbox); ok(!str_contains($queue, 'never-export@') && !str_contains($entry->base->author_id, '@'), 'Private author identifiers were exported.');
});
test('Pending comments wait for approval and edits use update envelopes', static function (): void {
    $id = local(post('https://news.example/moderated'), 'Pending', 0, 0); ok(!isset(state()->wp_exports->{(string) $id}), 'An unapproved comment was exported.');
    wp_set_comment_status($id, 'approve'); $entry = state()->wp_exports->{(string) $id};
    wp_update_comment(['comment_ID' => $id, 'comment_content' => 'Edited content']);
    $updates = array_filter(get_object_vars(state()->outbox), static fn(object $item): bool => ($item->body->comment_id ?? '') === $entry->id && ($item->body->operation ?? '') === 'update'); eq(count($updates), 1);
});
test('REST edits the exact news field and rejects non-HTTPS URLs', static function () use ($plugin): void {
    $id = post(); $request = new WP_REST_Request('POST', '/wp/v2/posts/' . $id); $request->set_body_params(['meta' => ['ONFC_news_url' => 'https://news.example/rest']]);
    $response = rest_do_request($request); eq($response->get_status(), 200); eq($plugin->bridge->newsURL($id), 'https://news.example/rest');
    $request = new WP_REST_Request('POST', '/wp/v2/posts/' . $id); $request->set_body_params(['meta' => ['ONFC_news_url' => 'http://news.example/invalid']]); eq(rest_do_request($request)->get_status(), 400);
});
test('Existing comment linkage remains immutable after an article field change', static function () use ($plugin): void {
    $postId = post('https://news.example/old'); $first = local($postId); update_post_meta($postId, 'ONFC_news_url', 'https://news.example/new'); $plugin->bridge->capture($first); $second = local($postId);
    eq(state()->wp_exports->{(string) $first}->base->news_url, 'https://news.example/old'); eq(state()->wp_exports->{(string) $second}->base->news_url, 'https://news.example/new');
});
test('Private and password-protected posts do not federate', static function (): void {
    $id = local(post('https://news.example/private', 'post', 'private')); ok(!isset(state()->wp_exports->{(string) $id}), 'A private comment was exported.');
    $post = post('https://news.example/password'); wp_update_post(['ID' => $post, 'post_password' => 'test-only']); $id = local($post); ok(!isset(state()->wp_exports->{(string) $id}), 'A password-protected comment was exported.');
});
test('Deletion purges export snapshots and republishing uses a new origin ID', static function () use ($plugin): void {
    $id = local(post('https://news.example/delete')); $old = state()->wp_exports->{(string) $id}->id; wp_set_comment_status($id, 'hold'); $entry = state()->wp_exports->{(string) $id};
    ok($entry->deleted && !isset($entry->base), 'Deleted export attribution was retained.'); wp_set_comment_status($id, 'approve'); ok(state()->wp_exports->{(string) $id}->id !== $old, 'A deleted origin ID was reused.');
});
test('Hard deletion with vote and language metadata cannot recreate an export', static function (): void {
    $id = local(post('https://news.example/delete-metadata')); update_comment_meta($id, 'ONCF_upvotes', 3); update_comment_meta($id, 'ONCF_downvotes', 1); update_comment_meta($id, 'ONCF_language', 'en');
    $origin = state()->wp_exports->{(string) $id}->id;
    wp_delete_comment($id, true); $entry = state()->wp_exports->{(string) $id};
    eq($entry->id, $origin); eq($entry->deleted ?? false, true); ok(!isset($entry->base), 'Deletion retained attribution.');
    foreach (state()->outbox as $item) {
        if (($item->body->operation ?? '') === 'create' && ($item->body->comment->news_url ?? '') === 'https://news.example/delete-metadata') {
            eq($item->body->comment_id, $origin);
        }
    }
});

test('Deletion while globally offline is journaled for recovery', static function () use ($plugin): void {
    $id = local(post('https://news.example/offline-delete')); $settings = Settings::get(); $settings['enabled'] = false; update_option(Settings::OPTION, $settings, false);
    wp_delete_comment($id, true); ok(isset(state()->wp_dirty->{(string) $id}), 'The offline deletion was lost.');
    $settings['enabled'] = true; update_option(Settings::OPTION, $settings, false); $plugin->bridge->reconcileDirty(); ok(state()->wp_exports->{(string) $id}->deleted, 'The offline deletion was not recovered.');
});
test('Worker sends signed operations to the independent PHP engine', static function () use ($plugin, $peer): void {
    $id = local(post('https://news.example/delivery')); $origin = state()->wp_exports->{(string) $id}->id;
    for ($i = 0; $i < 5; $i++) { $plugin->worker(); }
    $found = $peer->store->transaction(static fn(object $s): bool => isset($s->comments->{$origin})); ok($found, 'The WordPress origin comment did not reach the PHP receiver.');
});
test('Incoming comments project to every matching post and page without loops', static function () use ($plugin): void {
    $news = 'https://news.example/shared'; $post = post($news); $page = post($news, 'page'); $wrong = post('https://news.example/other'); $before = count(get_object_vars(state()->wp_exports));
    $op = remote($news); receive($op); $plugin->bridge->project();
    ok(imported($op->comment_id, $post) > 0 && imported($op->comment_id, $page) > 0 && imported($op->comment_id, $wrong) === 0, 'Article matching is incorrect.'); eq(count(get_object_vars(state()->wp_exports)), $before);
    $local = get_comment(imported($op->comment_id, $post)); eq($local->comment_author_email, ''); eq($local->comment_author_IP, '');
});
test('Inbound content is escaped even if the plugin is later deactivated', static function () use ($plugin): void {
    $post = post('https://news.example/xss'); $op = remote('https://news.example/xss', '<script>alert(1)</script><img src=x onerror=alert(1)>'); $op->comment->author_name = '<script>bad</script>'; receive($op); $plugin->bridge->project();
    $native = get_comment(imported($op->comment_id, $post)); ok(!str_contains($native->comment_content, '<script>') && !str_contains($native->comment_author, '<script>'), 'Unsafe markup was stored in native fields.');
    $rendered = $plugin->bridge->render('', $native); ok(!str_contains($rendered, '<script>') && str_contains($rendered, '&lt;script&gt;'), 'Remote plain text was interpreted as markup.');
});
test('Protocol author limits survive native MySQL byte limits', static function () use ($plugin): void {
    foreach (['unicode' => str_repeat('😀', 200), 'escaped' => str_repeat('&<>"', 50)] as $case => $author) {
        $news = 'https://news.example/author-bytes-' . $case; $post = post($news); $op = remote($news); $op->comment->author_name = $author;
        receive($op); $plugin->bridge->project(); $id = imported($op->comment_id, $post); ok($id > 0, 'A valid protocol author was not projected.');
        $native = get_comment($id); ok(strlen($native->comment_author) <= 255, 'The native author exceeds its byte limit.');
        $payload = Json::parse((string) get_comment_meta($id, '_oncf_payload', true)); eq($payload->author_name, $author);
        ok(str_contains($plugin->bridge->render('', $native), esc_html($author)), 'The full origin author was not preserved for display.');
    }
});
test('Protocol content limits survive native MySQL byte limits', static function () use ($plugin): void {
    foreach (['unicode' => str_repeat('😀', 20000), 'escaped' => str_repeat('&', 20000)] as $case => $content) {
        $news = 'https://news.example/content-bytes-' . $case; $post = post($news); $op = remote($news, $content);
        receive($op); $plugin->bridge->project(); $id = imported($op->comment_id, $post); ok($id > 0, 'Valid protocol content was not projected.');
        $native = get_comment($id); ok(strlen($native->comment_content) <= 65535, 'The native comment exceeds its byte limit.');
        $payload = Json::parse((string) get_comment_meta($id, '_oncf_payload', true)); eq($payload->content, $content);
        ok(str_contains($plugin->bridge->render('', $native), esc_html($content)), 'The full origin content was not preserved for display.');
    }
});
test('Replies map native parents and cross-origin local replies stay local', static function () use ($plugin): void {
    $post = post('https://news.example/thread'); $parent = remote('https://news.example/thread'); receive($parent); $reply = remote('https://news.example/thread', 'Remote reply', $parent->comment_id); receive($reply); $plugin->bridge->project();
    $nativeParent = imported($parent->comment_id, $post); eq((int) get_comment(imported($reply->comment_id, $post))->comment_parent, $nativeParent);
    $local = local($post, 'Local reply under a foreign parent', $nativeParent); ok(!isset(state()->wp_exports->{(string) $local}), 'A cross-origin reply was federated.');
});
test('Vote-only projection accepts a successful unchanged MySQL row', static function () use ($plugin): void {
    $news = 'https://news.example/vote-only-projection'; $post = post($news); $op = remote($news, 'Unchanged native text'); receive($op); $plugin->bridge->project();
    $id = imported($op->comment_id, $post);
    $update = Json::object(['protocol_version' => Config::VERSION, 'operation' => 'update', 'operation_id' => Validation::newUuid(), 'comment_id' => $op->comment_id,
        'sequence' => 2, 'update_type' => 'votes', 'comment' => Json::object(['id' => $op->comment_id, 'upvotes' => 3])]);
    receive($update, 'updates'); $plugin->bridge->project();
    eq(imported($op->comment_id, $post), $id); eq(get_comment($id)->comment_content, 'Unchanged native text');
    eq(Json::parse(get_comment_meta($id, '_oncf_payload', true))->upvotes, 3);
});

test('Origin deletion removes native content and attribution but preserves threading', static function () use ($plugin): void {
    $post = post('https://news.example/tombstone'); $parent = remote('https://news.example/tombstone', 'Private text to erase'); receive($parent); $reply = remote('https://news.example/tombstone', 'Reply', $parent->comment_id); receive($reply); $plugin->bridge->project();
    $delete = Json::object(['protocol_version' => Config::VERSION, 'operation' => 'delete', 'operation_id' => Validation::newUuid(), 'comment_id' => $parent->comment_id, 'sequence' => 9]); receive($delete, 'deletions'); $plugin->bridge->project();
    $id = imported($parent->comment_id, $post); eq(get_comment($id)->comment_content, 'Original comment deleted.'); eq(get_comment_meta($id, '_oncf_payload', true), ''); eq(get_comment_meta($id, '_oncf_author_id', true), '');
    eq((int) get_comment(imported($reply->comment_id, $post))->comment_parent, $id);
});
test('Local moderation does not relay or reapprove imported comments', static function () use ($plugin): void {
    $post = post('https://news.example/local-moderation'); $op = remote('https://news.example/local-moderation'); receive($op); $plugin->bridge->project(); $id = imported($op->comment_id, $post);
    $before = count(get_object_vars(state()->outbox)); wp_set_comment_status($id, 'spam'); $plugin->bridge->project(); eq(get_comment($id)->comment_approved, 'spam'); eq(count(get_object_vars(state()->outbox)), $before);
});
test('Changing the article nexus hides old imported comments and can restore them', static function () use ($plugin): void {
    $post = post('https://news.example/move-old'); $op = remote('https://news.example/move-old'); receive($op); $plugin->bridge->project(); $id = imported($op->comment_id, $post);
    update_post_meta($post, 'ONFC_news_url', 'https://news.example/move-new'); $plugin->bridge->project(); eq(get_comment($id)->comment_approved, '0');
    update_post_meta($post, 'ONFC_news_url', 'https://news.example/move-old'); $plugin->bridge->project(); eq(get_comment($id)->comment_approved, '1');
});
test('Unknown vote totals stay absent and explicit zero is exported', static function (): void {
    $id = local(post('https://news.example/votes')); $entry = state()->wp_exports->{(string) $id}; update_comment_meta($id, 'ONCF_upvotes', 0);
    $found = false; foreach (state()->outbox as $item) { if (($item->body->comment_id ?? '') === $entry->id && ($item->body->update_type ?? '') === 'votes') { eq($item->body->comment->upvotes, 0); $found = true; } } ok($found, 'The explicit zero vote update was omitted.');
});
test('Backoffice renders all configuration tabs without exposing private keys', static function (): void {
    $admin = new Backoffice(Plugin::instance()); $secret = state()->identity->secret;
    foreach (['general', 'peers', 'requests', 'queue', 'moderation', 'diagnostics'] as $tab) { $_GET['tab'] = $tab; ob_start(); $admin->render(); $html = ob_get_clean(); ok(str_contains($html, 'ONCF Federation') && !str_contains($html, $secret), 'Backoffice rendering or secret handling failed: ' . $tab); }
});
test('Directory button prefills only public website details in the GitHub form', static function (): void {
    $admin = new Backoffice(Plugin::instance()); $oldName = get_option('blogname');
    update_option('blogname', 'News & "Quotes" / Unicode 😀');
    $url = $admin->directoryURL(); $parts = wp_parse_url($url); parse_str($parts['query'], $query);
    eq($parts['scheme'], 'https'); eq($parts['host'], 'github.com'); eq($parts['path'], '/rafapedroche/oncf-protocol/issues/new');
    eq($query, ['template' => 'directory-registration.yml', 'website_name' => 'News & "Quotes" / Unicode 😀', 'domain' => 'wordpress.example', 'website_url' => 'https://wordpress.example/', 'supported_languages' => Settings::directoryLanguages()]);
    $_GET['tab'] = 'general'; ob_start(); $admin->render(); $html = ob_get_clean();
    ok(str_contains($html, 'Submit to the ONCF directory') && str_contains($html, 'rel="noopener noreferrer"'), 'The safe directory button was not rendered.');
    ok(!str_contains($url, state()->identity->secret), 'The directory URL contains a private key.');
    update_option('blogname', $oldName);
});
test('Directory submission sends the saved base languages or the all-languages marker', static function (): void {
    foreach ([['selected', ['es'], false, 'es'], ['selected', ['es', 'en'], true, 'en, es, und'], ['selected', [], true, 'und'], ['all', ['es'], false, '*']] as [$mode, $codes, $unknown, $expected]) {
        importPolicy($mode, $codes, $unknown, static function () use ($expected): void {
            parse_str((string) wp_parse_url((new Backoffice(Plugin::instance()))->directoryURL(), PHP_URL_QUERY), $query);
            eq($query['supported_languages'], $expected);
        });
    }
});
test('Backoffice rejects visitors and invalid CSRF nonces', static function (): void {
    $handler = static fn(): Closure => static function (string $message, string $title, array $args): never { throw new RuntimeException($message, (int) ($args['response'] ?? 500)); };
    add_filter('wp_die_handler', $handler); $admin = new Backoffice(Plugin::instance());
    wp_set_current_user(0); try { $admin->submit(); throw new RuntimeException('A visitor reached administration.'); } catch (RuntimeException $e) { eq($e->getCode(), 403); }
    wp_set_current_user((int) get_user_by('login', 'oncf-admin')->ID); $_POST['oncf_nonce'] = 'invalid'; try { $admin->submit(); throw new RuntimeException('An invalid nonce was accepted.'); } catch (RuntimeException $e) { eq($e->getCode(), 403); } $_POST = []; remove_filter('wp_die_handler', $handler);
});
test('State callbacks roll back on failure', static function () use ($plugin): void {
    try { $plugin->engine()->store->transaction(static function (object $s): void { $s->test_rollback = true; throw new RuntimeException('Rollback.'); }); } catch (RuntimeException) {}
    ok(!isset(state()->test_rollback), 'Failed state mutations were persisted.');
});
test('Repeated activation preserves native MySQL table schemas', static function (): void {
    global $wpdb;
    if (!extension_loaded('mysqli') || !($wpdb->dbh instanceof mysqli)) { return; }
    $snapshot = static function () use ($wpdb): array {
        $schemas = []; foreach (['oncf_state', 'oncf_articles', 'oncf_projection'] as $name) { $schemas[$name] = $wpdb->get_results('SHOW FULL COLUMNS FROM ' . $wpdb->prefix . $name); } return $schemas;
    };
    $before = $snapshot(); Plugin::activate(); eq($snapshot(), $before);
});
test('Projection pagination eventually reaches comments beyond the first batch', static function () use ($plugin): void {
    $post = post('https://news.example/large-thread');
    for ($i = 0; $i < 105; $i++) { receive(remote('https://news.example/large-thread', 'Comment ' . $i)); }
    for ($i = 0; $i < 3; $i++) { $plugin->bridge->project(); }
    global $wpdb; eq((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}oncf_projection WHERE post_id=%d", $post)), 105);
});
test('Deactivation preserves history and hides representations without their renderer', static function () use ($plugin): void {
    $post = post('https://news.example/deactivate'); $op = remote('https://news.example/deactivate'); receive($op);
    for ($i = 0; $i < 3; $i++) { $plugin->bridge->project(); }
    $id = imported($op->comment_id, $post); ok($id > 0, 'The fixture was not projected.'); $before = count(get_object_vars(state()->operations));
    Plugin::deactivate(); eq(get_comment($id)->comment_approved, '0'); eq(count(get_object_vars(state()->operations)), $before); eq(wp_next_scheduled('oncf_worker'), false);
    for ($i = 0; $i < 3; $i++) { $plugin->bridge->project(); } eq(get_comment($id)->comment_approved, '1');
});
$vectors = Json::parse(file_get_contents($root . '/TEST_VECTORS.json'));
foreach ($vectors->fingerprints as $i => $f) { test('Official fingerprint ' . $i, static function () use ($f): void { foreach ($f->bodies_utf8 as $raw) { eq(Json::canonical(Json::parse($raw)), $f->canonical_utf8); eq(Json::fingerprint(Json::parse($raw)), $f->sha256); } }); }
foreach (array_merge([Json::object(['request' => $vectors->request, 'response' => $vectors->response])], $vectors->federation_exchanges) as $i => $exchange) {
    test('Official signed exchange ' . $i, static function () use ($exchange, $vectors): void {
        $keys = []; foreach ($vectors->keys as $key) { $keys[$key->domain] = $key->public_key; }
        foreach (['request', 'response'] as $side) { $message = $exchange->{$side}; $h = $message->headers; eq(hash('sha256', $message->body_utf8), $h->{'ONCF-Content-Hash'});
            ok(Crypto::verify($message->canonical_utf8, $h->{'ONCF-Signature'}, $keys[$h->{'ONCF-Domain'}]), 'Fixture signature did not verify.');
        }
    });
}
$scenarios = Json::parse(file_get_contents($root . '/FEDERATION_SCENARIOS.json'));
foreach ($scenarios->cases as $index => $scenario) {
    test('Official negotiation scenario: ' . $scenario->name, static function () use ($index, $scenario): void {
        $clock = new class extends \ONCF\WordPress\Protocol\Clock { public int $time; public function __construct() { $this->time = time(); } public function now(): int { return $this->time; } };
        $app = new Application(Settings::config(), $clock); $domain = 'scenario-' . $index . '.example'; $agreement = Validation::newUuid();
        $app->store->transaction(static fn(object $s) => $app->peers->rules($s, $domain, Json::object(['agreement_id' => $agreement, 'links' => Json::object(array_fill_keys(Config::LINKS, false)), 'source_ips' => [], 'ip_scope' => []])));
        $original = Json::object(['protocol_version' => Config::VERSION, 'operation' => 'federation.request', 'operation_id' => Validation::newUuid(), 'requesting_domain' => $domain, 'target_domain' => $app->config->domain]);
        $handle = static fn(object $body) => $app->store->transaction(static fn(object $s) => $app->negotiations->handle($s, $domain, $body));
        $handle($original); $last = null;
        foreach ($scenario->events as $i => $event) {
            $response = null;
            if ($event === 'manual_accept' || $event === 'manual_reject') { $app->store->transaction(static fn(object $s) => $app->negotiations->decide($s, $domain, $original->operation_id, $event === 'manual_accept', $event === 'manual_accept' ? $agreement : null)); $response = $handle($original); }
            elseif ($event === 'deadline') { $clock->time += 2592000; $response = $handle($original); }
            elseif ($event === 'poll') { $response = $handle($original); }
            elseif ($event === 'revoke_local') { $app->store->transaction(static fn(object $s) => $app->peers->revoke($s, $domain)); }
            elseif ($event === 'retry_confirm') { $response = $handle($last); }
            elseif (in_array($event, ['confirm', 'confirm_wrong_agreement', 'confirm_at_deadline'], true)) {
                if ($event === 'confirm_at_deadline') { $clock->time += 2592000; }
                $last = Json::copy($original); $last->operation = 'federation.confirm'; $last->operation_id = Validation::newUuid(); $last->request_operation_id = $original->operation_id; $last->agreement_id = $event === 'confirm_wrong_agreement' ? Validation::newUuid() : $agreement; $response = $handle($last);
            } elseif (in_array($event, ['cancel', 'cancel_at_deadline'], true)) {
                if ($event === 'cancel_at_deadline') { $clock->time += 2592000; }
                $cancel = Json::copy($original); $cancel->operation = 'federation.cancel'; $cancel->operation_id = Validation::newUuid(); $cancel->request_operation_id = $original->operation_id; $response = $handle($cancel);
            } else { throw new RuntimeException('Unknown scenario event.'); }
            if ($response) { eq($response->http, $scenario->http[$i]); eq($response->body->code, $scenario->codes[$i]); }
            $app->store->transaction(static function (object $s) use ($scenario, $domain, $original, $i): void { eq($s->negotiations->{$domain . '|' . $original->operation_id}->state, $scenario->states[$i]); eq($s->peers->{$domain}->authorized ?? false, $scenario->grants[$i]); });
        }
    });
}
foreach ($tests as $name => $action) { if (($filter = getenv('ONCF_WP_TEST_FILTER')) && !str_contains($name, $filter)) { continue; } try { $action(); $passed++; echo "PASS $name\n"; } catch (Throwable $e) { fwrite(STDERR, "FAIL $name: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n"); exit(1); } }
echo "$passed WordPress and protocol checks passed.\n";
