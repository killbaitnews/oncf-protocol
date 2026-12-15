<?php
declare(strict_types=1);

namespace Oncf\Tests;

use Oncf\Config;
use Oncf\Crypto;
use Oncf\HttpRequest;
use Oncf\HttpResponse;
use Oncf\Json;
use Oncf\Outcome;
use Oncf\Peers;
use Oncf\ProtocolError;
use Oncf\PublicHttp;
use Oncf\Store;
use Oncf\Validation;

require dirname(__DIR__) . '/bootstrap.php';
require __DIR__ . '/Support.php';

$tests = [];
function test(string $name, callable $action): void
{
    global $tests;
    $tests[$name] = $action;
}

$root = dirname(__DIR__, 3);
$vectors = Json::parse(file_get_contents($root . '/TEST_VECTORS.json'));
foreach ($vectors->fingerprints as $index => $fixture) {
    test('official fingerprint ' . $index, static function () use ($fixture): void {
        foreach ($fixture->bodies_utf8 as $raw) {
            $value = Json::parse($raw);
            eq($fixture->canonical_utf8, Json::canonical($value));
            eq($fixture->sha256, Json::fingerprint($value));
        }
    });
}
$exchanges = [Json::object(['request' => $vectors->request, 'response' => $vectors->response]), ...$vectors->federation_exchanges];
foreach ($exchanges as $index => $exchange) {
    test('official request and response signatures ' . $index, static function () use ($exchange, $vectors): void {
        foreach (['request', 'response'] as $side) {
            $message = $exchange->{$side};
            $headers = get_object_vars($message->headers);
            $public = null;
            foreach ($vectors->keys as $key) {
                if ($key->domain === $headers['ONCF-Domain']) {
                    $public = $key->public_key;
                }
            }
            ok($public !== null);
            eq($headers['ONCF-Content-Hash'], hash('sha256', $message->body_utf8));
            if ($side === 'request') {
                $canonical = Crypto::request(Config::VERSION, $message->method, $message->path, $headers['ONCF-Domain'], $message->receiver_domain, $headers['ONCF-Key-Id'], $headers['ONCF-Timestamp'], $headers['ONCF-Nonce'], $headers['ONCF-Content-Hash'], $headers['ONCF-Request-Id']);
            } else {
                $canonical = Crypto::response(Config::VERSION, $message->http_status, $exchange->request->method, $exchange->request->path, $headers['ONCF-Domain'], $exchange->request->headers->{'ONCF-Domain'}, $headers['ONCF-Key-Id'], $headers['ONCF-Timestamp'], $headers['ONCF-Request-Id'], $headers['ONCF-Content-Hash']);
            }
            eq($message->canonical_utf8, $canonical);
            ok(Crypto::verify($canonical, $headers['ONCF-Signature'], $public));
            eq(false, Crypto::verify($canonical . 'x', $headers['ONCF-Signature'], $public));
        }
    });
}
foreach (['{"a":1,"a":2}', '{"a":1,"\u0061":2}', '{"x":-1}', '{"x":1.0}', '{"x":1e3}', '{"x":9007199254740992}', '{"x":"\ud800"}', '{} {}', '[1,]', '{"a":}', '{"x":01}', "{\"x\":\"\xff\"}"] as $index => $raw) {
    test('strict JSON rejection ' . $index, static fn() => raises(static fn() => Json::parse($raw), 'invalid_request'));
}
test('canonical escaping, scalar order, numeric object keys, and empty objects', static function (): void {
    $object = Json::parse('{"\ud800\udc00":1,"\ue000":2,"x":"\n\t","0":{},"a":[],"zero":-0}');
    eq('{"0":{},"a":[],"x":"\\u000a\\u0009","zero":0,"' . "\u{e000}" . '":2,"' . "\u{10000}" . '":1}', Json::canonical($object));
    eq('225c5c5c2222', bin2hex(Json::canonical('\\"')));
});

test('ordered processing drains pending operations', static function (): void {
    $app = app(); authorize($app);
    eq('success', process($app, create())->body->code);
    $third = update(3);
    eq(202, process($app, $third)->http);
    eq(2, process($app, $third)->body->details->expected_sequence);
    eq(200, process($app, update(2))->http);
    eq(200, process($app, $third)->http);
    eq('edit-3', section($app, 'comments')->{'c@origin.example'}->content);
});
test('delete crosses gaps and preserves historical results', static function (): void {
    $app = app(); authorize($app);
    $first = create(); $pending = update(9);
    process($app, $first); process($app, $pending);
    eq('success', process($app, operation('delete', 5))->body->code);
    eq(0, count(get_object_vars(section($app, 'comments'))));
    eq('comment_deleted', process($app, $pending)->body->code);
    eq('success', process($app, $first)->body->code);
    eq('comment_deleted', process($app, update(2))->body->code);
    $first->comment->content = 'changed';
    eq('duplicate_operation_conflict', process($app, $first)->body->code);
    ok(!str_contains(Json::encode(section($app, 'operations')), 'Author'));
    eq(0, count(get_object_vars(section($app, 'payloads'))));
});
test('unknown deletion prevents resurrection permanently', static function (): void {
    $app = app(); authorize($app);
    process($app, operation('delete', 20));
    eq('comment_deleted', process($app, create())->body->code);
});
test('skip abandons pending ranges without changing content', static function (): void {
    $app = app(); authorize($app); process($app, create());
    $pending = update(4); process($app, $pending);
    eq('success', process($app, operation('skip', 5))->body->code);
    eq('sequence_skipped', process($app, $pending)->body->code);
    eq("Hello\nworld", section($app, 'comments')->{'c@origin.example'}->content);
    eq('stale_operation', process($app, update(3))->body->code);
    eq('success', process($app, update(6))->body->code);
});
test('skip requires consumed creation and retains final rejection', static function (): void {
    $app = app(); authorize($app); $skip = operation('skip', 5);
    eq('recovery_requires_create', process($app, $skip)->body->code);
    process($app, create());
    eq('recovery_requires_create', process($app, $skip)->body->code);
    eq('success', process($app, operation('skip', 5))->body->code);
});
test('sequence reservations survive expiry and exact resupply resumes processing', static function (): void {
    $clock = new TestClock(); $app = app(clock: $clock); authorize($app); process($app, create());
    $third = update(3); process($app, $third); $clock->time += 604800;
    $app->store->transaction(fn(object $state) => $app->operations->expire($state));
    eq('pending_expired', section($app, 'operations')->{'origin.example|' . $third->operation_id}->result->body->code);
    eq('sequence_conflict', process($app, update(3))->body->code);
    process($app, update(2)); eq('success', process($app, $third)->body->code);
});
test('pending retries do not restart their expiry clock', static function (): void {
    $clock = new TestClock(); $app = app(clock: $clock); authorize($app); process($app, create());
    $third = update(3); process($app, $third); $clock->time += 518400; process($app, $third); $clock->time += 86400;
    $app->store->transaction(fn(object $state) => $app->operations->expire($state));
    eq(0, count(get_object_vars(section($app, 'payloads'))));
});
test('pre-admission rejection does not reserve a sequence', static function (): void {
    $app = app(); authorize($app); process($app, create());
    $app->config->capabilities['supports_edits'] = false; $bad = update(2);
    eq('unsupported_capability', process($app, $bad)->body->code);
    $app->config->capabilities['supports_edits'] = true;
    eq('success', process($app, update(2))->body->code);
    eq('unsupported_capability', process($app, $bad)->body->code);
});
test('admitted capability decisions survive a capability change', static function (): void {
    $app = app(); authorize($app); process($app, create()); $third = update(3); process($app, $third);
    $app->config->capabilities['supports_edits'] = false;
    process($app, operation('skip', 2)); eq('success', process($app, $third)->body->code);
});
test('state-dependent rejection consumes its sequence', static function (): void {
    $app = app(); authorize($app); process($app, create()); $bad = update(2); $bad->comment->updated_at = '2026-12-15T08:00:00Z';
    eq('invalid_request', process($app, $bad)->body->code);
    eq('success', process($app, update(3))->body->code);
});
test('silent suppression survives unblocking', static function (): void {
    $app = app(); authorize($app);
    $app->store->transaction(static fn(object $state) => Store::section($state, 'blocks')->{'origin.example|opaque'} = true);
    eq('success', process($app, create())->body->code);
    $app->store->transaction(static fn(object $state) => Store::section($state, 'blocks')->{'origin.example|opaque'} = false);
    eq('success', process($app, update(2))->body->code);
    eq(0, count(get_object_vars(section($app, 'comments'))));
    eq('success', process($app, operation('delete', 5))->body->code);
});
test('unknown parent suppresses a reply stream', static function (): void {
    $app = app(); authorize($app); $op = create(); $op->comment->in_reply_to = 'parent@origin.example';
    eq('reply_target_unknown', process($app, $op)->body->code);
    eq('success', process($app, update(2))->body->code);
    eq(0, count(get_object_vars(section($app, 'comments'))));
});
test('deleted parents allow replies without resurrecting parent identity', static function (): void {
    $app = app(); authorize($app); process($app, operation('delete', 1, 'parent@origin.example'));
    $op = create(); $op->comment->in_reply_to = 'parent@origin.example';
    eq('success', process($app, $op)->body->code);
});
test('pauses remain independent and delete and final retries stay eligible', static function (): void {
    $app = app(); authorize($app); $first = create(); process($app, $first);
    $app->store->transaction(static function (object $state): void { $peer = Store::entry($state, 'peers', 'origin.example'); $peer->outgoing = false; $peer->accepting = false; });
    eq('success', process($app, $first)->body->code);
    eq('federation_paused', process($app, update(2))->body->code);
    eq('federation_paused', process($app, operation('skip', 3))->body->code);
    eq('success', process($app, operation('delete', 8))->body->code);
});
test('updates preserve omitted values and remove explicit optional values', static function (): void {
    $app = app(); authorize($app); $op = create();
    $op->comment->comment_url = 'https://origin.example/c'; $op->comment->upvotes = 3;
    $op->comment->images = [Json::object(['url' => 'https://media.example/i', 'mime_type' => 'image/png'])];
    process($app, $op); $patch = update(2); $patch->comment->comment_url = null; $patch->comment->images = []; process($app, $patch);
    $visible = section($app, 'comments')->{'c@origin.example'};
    eq(false, property_exists($visible, 'comment_url')); eq([], $visible->images); eq(3, $visible->upvotes); eq('https://news.example/a/?x=1', $visible->news_url);
});
test('immutable fields are rejected even when unchanged', static function (): void {
    $app = app(); authorize($app); process($app, create()); $bad = update(2); $bad->comment->author_name = 'Author';
    eq('invalid_request', process($app, $bad)->body->code); eq('success', process($app, update(2))->body->code);
});

$scenarios = Json::parse(file_get_contents($root . '/FEDERATION_SCENARIOS.json'));
foreach ($scenarios->cases as $scenario) {
    test('official negotiation scenario: ' . $scenario->name, static function () use ($scenario): void {
        $clock = new TestClock(); $app = app(clock: $clock); $agreement = Validation::newUuid();
        $app->store->transaction(fn(object $state) => $app->peers->rules($state, 'origin.example', rules($agreement)));
        $original = request('federation.request'); eq(202, negotiate($app, $original)->http); $lastConfirm = null;
        foreach ($scenario->events as $index => $event) {
            $response = null;
            switch ($event) {
                case 'manual_accept':
                    $app->store->transaction(fn(object $state) => $app->negotiations->decide($state, 'origin.example', $original->operation_id, true, $agreement));
                    $response = negotiate($app, $original); break;
                case 'manual_reject':
                    $app->store->transaction(fn(object $state) => $app->negotiations->decide($state, 'origin.example', $original->operation_id, false, null));
                    $response = negotiate($app, $original); break;
                case 'deadline': $clock->time += 2592000; $response = negotiate($app, $original); break;
                case 'poll': $response = negotiate($app, $original); break;
                case 'revoke_local': $app->store->transaction(fn(object $state) => $app->peers->revoke($state, 'origin.example')); break;
                case 'retry_confirm': $response = negotiate($app, $lastConfirm); break;
                case 'confirm': case 'confirm_wrong_agreement': case 'confirm_at_deadline':
                    if ($event === 'confirm_at_deadline') { $clock->time += 2592000; }
                    $lastConfirm = request('federation.confirm'); $lastConfirm->request_operation_id = $original->operation_id; $lastConfirm->agreement_id = $event === 'confirm_wrong_agreement' ? Validation::newUuid() : $agreement;
                    $response = negotiate($app, $lastConfirm); break;
                case 'cancel': case 'cancel_at_deadline':
                    if ($event === 'cancel_at_deadline') { $clock->time += 2592000; }
                    $cancel = request('federation.cancel'); $cancel->request_operation_id = $original->operation_id;
                    $response = negotiate($app, $cancel); break;
                default: throw new \RuntimeException('Unknown scenario event: ' . $event);
            }
            if ($response !== null) { eq($scenario->codes[$index], $response->body->code, $event); eq($scenario->http[$index], $response->http, $event); }
            eq($scenario->states[$index], section($app, 'negotiations')->{'origin.example|' . $original->operation_id}->state, $event);
            eq($scenario->grants[$index], section($app, 'peers')->{'origin.example'}->authorized ?? false, $event);
        }
    });
}

test('signed two-node transport and replay rejection', static function (): void {
    $clock = new TestClock(); $network = new Network(); $a = app('origin.example', $network, $clock); $b = app('receiver.example', $network, $clock);
    authorize($b); eq('success', $a->client->send('receiver.example', 'federation', create())->body->code);
    $last = null; foreach ($network->calls as [$domain, $call]) { if ($domain === 'receiver.example' && $call->method === 'POST' && $call->path() === '/oncf/v1/comments') { $last = $call; } }
    $replayed = $b->handle($last); eq(401, $replayed->status); eq('replay_detected', Json::parse($replayed->body)->code);
});
test('health before authorization grants no comment permission', static function (): void {
    $network = new Network(); $a = app('origin.example', $network); $b = app('receiver.example', $network);
    $health = $a->client->send('receiver.example', 'health', Json::object(['protocol_version' => Config::VERSION, 'requesting_domain' => 'origin.example']));
    eq(false, $health->body->authorized); eq(null, $health->body->relationship_id); eq('paused', $health->body->federation_status);
    foreach (Config::LINKS as $field) { eq(false, $health->body->capabilities->{$field}); }
    eq('unauthorized', $a->client->send('receiver.example', 'federation', create())->body->code);
});
test('batch failures remain isolated and pending snapshots reflect gap closure', static function (): void {
    $network = new Network(); $a = app('origin.example', $network); $b = app('receiver.example', $network); authorize($b);
    $large = create(); $large->comment->content = str_repeat('x', 20001);
    $result = $a->client->send('receiver.example', 'batch', Json::object(['protocol_version' => Config::VERSION, 'operations' => [$large, create(), new \stdClass()]]));
    eq([413, 200, 400], array_map(static fn(object $row): int => $row->http_status, $result->body->results));
    $result = $a->client->send('receiver.example', 'batch', Json::object(['protocol_version' => Config::VERSION, 'operations' => [update(3), update(2)]]));
    eq([200, 200], array_map(static fn(object $row): int => $row->http_status, $result->body->results));
});
test('malformed batches do not admit any operation', static function (): void {
    $network = new Network(); $a = app('origin.example', $network); $b = app('receiver.example', $network); authorize($b);
    $result = $a->client->send('receiver.example', 'batch', Json::object(['protocol_version' => Config::VERSION, 'operations' => [create(), Json::object(['operation' => 'federation.confirm'])]]));
    eq(400, $result->http); eq(0, count(get_object_vars(section($b, 'operations'))));
});
test('signed rate advice matches the HTTP header', static function (): void {
    $network = new Network(); $a = app('origin.example', $network); $b = app('receiver.example', $network); authorize($b); $b->config->requestsPerMinute = 0;
    $result = $a->client->send('receiver.example', 'federation', create()); eq(429, $result->http); eq(59, $result->body->retry_after);
});
test('source IP denial consumes no operation state', static function (): void {
    $network = new Network(); $a = app('origin.example', $network); $b = app('receiver.example', $network); authorize($b);
    $b->store->transaction(static fn(object $state) => Store::entry($state, 'peers', 'origin.example')->source_ips = ['192.0.2.0/24']);
    eq('source_ip_not_allowed', $a->client->send('receiver.example', 'federation', create())->body->code);
    eq(0, count(get_object_vars(section($b, 'operations'))));
    ok(Peers::inCidr('::ffff:192.0.2.1', '192.0.2.0/24')); ok(Peers::inCidr('2001:db8::1', '2001:db8::/32'));
});
foreach (['127.0.0.1', '10.1.1.1', '169.254.169.254', '100.64.1.1', '::1', 'fc00::1', 'fe80::1', '2001:db8::1', '::ffff:127.0.0.1'] as $address) {
    test('SSRF rejects ' . $address, static fn() => eq(false, PublicHttp::publicAddress($address)));
}
test('forwarding headers require a trusted proxy chain', static function (): void {
    $app = app(); eq('198.51.100.1', $app->source('198.51.100.1', '203.0.113.1'));
    $app->config->trustedProxies = ['10.0.0.0/8'];
    eq('203.0.113.5', $app->source('10.0.0.1', '192.0.2.3, 203.0.113.5, 10.1.1.1'));
});

test('complete administrative negotiation prepares A before confirmation and verifies health', static function (): void {
    $clock = new TestClock(); $network = new Network(); $a = app('a.example', $network, $clock); $b = app('b.example', $network, $clock);
    $requestId = admin($a, 'requests/b.example/start')->operation_id; $a->outbox->tick();
    $agreement = Validation::newUuid(); admin($a, 'peers/b.example/rules', rules($agreement)); admin($b, 'peers/a.example/rules', rules($agreement));
    admin($b, 'negotiations/a.example/' . $requestId . '/accept', Json::object(['agreement_id' => $agreement]));
    $clock->time += 60; $a->outbox->tick();
    eq('accepted', section($a, 'outgoing_intents')->{'b.example'}->request_state);
    admin($a, 'requests/b.example/confirm'); eq(true, section($a, 'peers')->{'b.example'}->authorized); eq(false, section($a, 'peers')->{'b.example'}->outgoing);
    $a->outbox->tick(); eq('confirmed', section($b, 'negotiations')->{'a.example|' . $requestId}->state);
    eq(true, section($a, 'peers')->{'b.example'}->confirmation_verified);
    admin($a, 'peers/b.example/enable-outgoing'); eq(true, section($a, 'peers')->{'b.example'}->outgoing);
    $body = create('a.example'); unset($body->sequence); admin($a, 'outbox/b.example', $body); $a->outbox->tick();
    eq("Hello\nworld", section($b, 'comments')->{'c@a.example'}->content);
});

foreach (['status', 'body', 'request-id', 'path', 'domain', 'duplicate-header', 'timestamp'] as $tampering) {
    test('response verification rejects tampered ' . $tampering, static function () use ($tampering): void {
        $clock = new TestClock(); $network = new Network(); $a = app('origin.example', $network, $clock); $b = app('receiver.example', $network, $clock); authorize($b);
        $network->intercept = static function (string $domain, HttpRequest $request, HttpResponse $response) use ($tampering, $clock, $b): HttpResponse {
            if ($domain !== 'receiver.example' || $request->method !== 'POST') { return $response; }
            switch ($tampering) {
                case 'status': $response->status = 409; break;
                case 'body': $response->body .= ' '; break;
                case 'request-id': $response->headers['ONCF-Request-Id'] = Validation::newUuid(); break;
                case 'domain': $response->headers['ONCF-Domain'] = 'other.example'; break;
                case 'duplicate-header': $response->headers['ONCF-Key-Id'] = ['ed25519-1', 'ed25519-1']; break;
                case 'timestamp': $clock->time += 301; break;
                case 'path':
                    $response->headers['ONCF-Signature'] = Crypto::sign(Crypto::response(Config::VERSION, 200, 'POST', '/wrong', 'receiver.example', 'origin.example', 'ed25519-1', $response->header('ONCF-Timestamp'), $response->header('ONCF-Request-Id'), $response->header('ONCF-Content-Hash')), $b->identity->secret); break;
            }
            return $response;
        };
        raises(static fn() => $a->client->send('receiver.example', 'federation', create()), 'invalid_signature');
    });
}
test('every retry uses fresh transport identity and preserves the operation', static function (): void {
    $network = new Network(); $a = app('origin.example', $network); $b = app('receiver.example', $network); authorize($b);
    $op = create(); $a->client->send('receiver.example', 'federation', $op); $a->client->send('receiver.example', 'federation', $op);
    $calls = []; foreach ($network->calls as [$domain, $request]) { if ($domain === 'receiver.example' && $request->path() === '/oncf/v1/comments') { $calls[] = $request; } }
    eq(2, count($calls)); ok($calls[0]->header('ONCF-Request-Id') !== $calls[1]->header('ONCF-Request-Id')); ok($calls[0]->header('ONCF-Nonce') !== $calls[1]->header('ONCF-Nonce')); eq($calls[0]->body, $calls[1]->body);
});
test('application errors use a signed invalid request correlation', static function (): void {
    $app = app(); $request = new HttpRequest('POST', '/oncf/v1/comments', ['Content-Type' => 'application/json'], '{'); $response = $app->handle($request);
    eq(400, $response->status); eq('invalid', $response->header('ONCF-Request-Id'));
    ok(Crypto::verify(Crypto::response(Config::VERSION, 400, 'POST', '/oncf/v1/comments', 'receiver.example', 'unknown', $app->config->keyId, $response->header('ONCF-Timestamp'), 'invalid', hash('sha256', $response->body)), $response->header('ONCF-Signature'), $app->identity->public));
});
test('oversized transport bodies fail before parsing', static function (): void {
    $app = app(); $response = $app->handle(new HttpRequest('POST', '/oncf/v1/comments', ['Content-Type' => 'application/json'], str_repeat(' ', 1048577))); eq(413, $response->status);
});
test('health sender identity is bound to the authenticated domain', static function (): void {
    $network = new Network(); $a = app('origin.example', $network); app('receiver.example', $network);
    eq('invalid_request', $a->client->send('receiver.example', 'health', Json::object(['protocol_version' => Config::VERSION, 'requesting_domain' => 'third.example']))->body->code);
});
test('control watermarks and operation ID scopes survive relationship changes', static function (): void {
    $app = app(); authorize($app); $first = create(); process($app, $first);
    $make = static function (int $sequence, bool $pause): object { return Json::object(['protocol_version' => Config::VERSION, 'operation' => $pause ? 'federation.pause' : 'federation.resume', 'operation_id' => Validation::newUuid(), 'control_sequence' => $sequence, 'reason' => 'maintenance', 'timestamp' => '2026-12-15T10:00:00Z']); };
    $resume = $make(3, false); eq('success', $app->store->transaction(fn(object $state) => $app->operations->control($state, 'origin.example', $resume))->body->code);
    eq('stale_operation', $app->store->transaction(fn(object $state) => $app->operations->control($state, 'origin.example', $make(2, true)))->body->code);
    $collision = $make(4, true); $collision->operation_id = $first->operation_id; eq('duplicate_operation_conflict', $app->store->transaction(fn(object $state) => $app->operations->control($state, 'origin.example', $collision))->body->code);
    eq(true, section($app, 'peers')->{'origin.example'}->remote_outgoing);
});
test('advisory language lists do not reject valid BCP 47 tags', static function (): void {
    $app = app(); authorize($app); $op = create(); $op->comment->language = 'de-CH-1901'; eq('success', process($app, $op)->body->code);
});
test('fractional timestamps preserve ordering beyond microseconds', static function (): void {
    $app = app(); authorize($app); $op = create(); $op->comment->published_at = '2026-12-15T09:00:00.123456789Z'; process($app, $op);
    $bad = update(2); $bad->comment->updated_at = '2026-12-15T09:00:00.123456788Z'; eq('invalid_request', process($app, $bad)->body->code);
    eq('success', process($app, update(3))->body->code);
});
test('unsupported media is omitted without rejecting core content', static function (): void {
    $app = app(); authorize($app); $app->config->capabilities['supports_images'] = false; $op = create(); $op->comment->images = [Json::object(['url' => 'https://media.example/a', 'mime_type' => 'image/png'])];
    eq('success', process($app, $op)->body->code); eq(false, isset(section($app, 'comments')->{'c@origin.example'}->images));
});
test('disabling new requests preserves admitted negotiations and contacts affect fingerprints', static function (): void {
    $app = app(); $original = request('federation.request'); $original->contact_emails = ['admin@origin.example']; negotiate($app, $original); $app->config->automaticFederation = false;
    eq(202, negotiate($app, $original)->http); eq('federation_requests_disabled', negotiate($app, request('federation.request'))->body->code);
    $original->contact_emails = ['other@origin.example']; eq('duplicate_operation_conflict', negotiate($app, $original)->body->code);
    ok(!str_contains(Json::encode(section($app, 'operations')), 'admin@origin.example'));
});
test('crossed requests are serialized without automatic replacement loops', static function (): void {
    $app = app(); $original = request('federation.request'); negotiate($app, $original); eq('federation_request_conflict', negotiate($app, request('federation.request'))->body->code);
    $app = app(); $app->store->transaction(static fn(object $state) => Store::section($state, 'outgoing_intents')->{'origin.example'} = Json::object(['request_id' => Validation::newUuid()]));
    eq('federation_request_conflict', negotiate($app, request('federation.request'))->body->code);
});
test('technical results omit refreshed metadata', static function (): void {
    $out = Outcome::make(200, 'accepted', 'success', Validation::newUuid()); $out->body->local_comment_url = 'https://local.example/c'; $out->body->contact_emails = ['admin@example.com']; $out->body->content = 'private';
    $raw = Json::encode($out->record()); eq(false, str_contains($raw, 'private')); eq(false, str_contains($raw, 'admin@')); eq(false, str_contains($raw, 'local.example'));
});
test('admin endpoints require a token and stay disabled by default', static function (): void {
    $app = app(); eq(403, $app->handle(new HttpRequest('GET', '/admin/oncf/peers', [], ''))->status); $app->config->adminToken = ''; eq(404, $app->handle(new HttpRequest('GET', '/admin/oncf/peers', [], ''))->status);
});
test('manual rejection replacement uses a new ID at the same unreserved sequence', static function (): void {
    $app = app(); $old = Validation::newUuid(); $comment = 'c@receiver.example';
    $app->store->transaction(static fn(object $state) => Store::section($state, 'outbox')->{'origin.example|' . $old} = Json::object(['domain' => 'origin.example', 'state' => 'failed', 'comment_id' => $comment, 'sequence' => 1, 'result' => Outcome::error(413, 'payload_too_large', $old)->record()]));
    $body = create('receiver.example'); unset($body->sequence); $new = admin($app, 'outbox/origin.example/' . $old . '/replace', Json::object(['pre_admission_rejection' => true, 'operation' => $body]))->operation_id;
    ok($old !== $new); eq(1, section($app, 'outbox')->{'origin.example|' . $new}->body->sequence); eq('replaced', section($app, 'outbox')->{'origin.example|' . $old}->state);
});
test('persistent identity and final outcomes survive a reopened database', static function (): void {
    $directory = sys_get_temp_dir() . '/oncf-test-' . bin2hex(random_bytes(6)); mkdir($directory, 0700); $path = $directory . '/state.sqlite';
    try { $a = app(database: $path); authorize($a); $first = create(); process($a, $first); $key = $a->identity->public; unset($a); $b = app(database: $path); eq($key, $b->identity->public); eq('success', process($b, $first)->body->code); ok(isset(section($b, 'comments')->{'c@origin.example'})); unset($b); }
    finally { foreach (glob($directory . '/*') as $file) { unlink($file); } rmdir($directory); }
});
test('lost delivery responses preserve operation identity and recover final results', static function (): void {
    $clock = new TestClock(); $network = new Network(); $a = app('a.example', $network, $clock); $b = app('b.example', $network, $clock); $agreement = Validation::newUuid(); $relationship = Validation::newUuid(); authorize($a, 'b.example', $agreement, $relationship); authorize($b, 'a.example', $agreement, $relationship);
    $body = create('a.example'); unset($body->sequence); $id = admin($a, 'outbox/b.example', $body)->operation_id;
    $dropped = false; $network->intercept = static function (string $domain, HttpRequest $request, HttpResponse $response) use (&$dropped): HttpResponse { if (!$dropped && $request->path() === '/oncf/v1/comments') { $dropped = true; throw new ProtocolError(503, 'service_unavailable'); } return $response; };
    $a->outbox->tick(); $original = section($a, 'outbox')->{'b.example|' . $id}->body; eq(1, $original->sequence); ok(isset(section($b, 'comments')->{'c@a.example'}));
    $clock->time += 120; $a->outbox->tick(); eq('complete', section($a, 'outbox')->{'b.example|' . $id}->state);
    $bodies = []; foreach ($network->calls as [$domain, $call]) { if ($call->path() === '/oncf/v1/comments') { $bodies[] = $call->body; } } eq(2, count($bodies)); eq($bodies[0], $bodies[1]);
});
test('outgoing pause keeps new operations unsequenced but allows deletion', static function (): void {
    $network = new Network(); $a = app('a.example', $network); $b = app('b.example', $network); $agreement = Validation::newUuid(); $relationship = Validation::newUuid(); authorize($a, 'b.example', $agreement, $relationship); authorize($b, 'a.example', $agreement, $relationship);
    $a->store->transaction(static fn(object $state) => Store::entry($state, 'peers', 'b.example')->outgoing = false);
    $body = create('a.example'); unset($body->sequence); $id = admin($a, 'outbox/b.example', $body)->operation_id; $a->outbox->tick(); eq(false, isset(section($a, 'outbox')->{'b.example|' . $id}->body->sequence));
    $delete = operation('delete', 1, 'c@a.example'); unset($delete->sequence); $deleteId = admin($a, 'outbox/b.example', $delete)->operation_id; $a->outbox->tick(); eq('complete', section($a, 'outbox')->{'b.example|' . $deleteId}->state); eq('superseded', section($a, 'outbox')->{'b.example|' . $id}->state);
});
test('seven-day delivery limit requires explicit recovery without renumbering', static function (): void {
    $clock = new TestClock(); $network = new Network(); $a = app('a.example', $network, $clock); $b = app('b.example', $network, $clock); $agreement = Validation::newUuid(); $relationship = Validation::newUuid(); authorize($a, 'b.example', $agreement, $relationship); authorize($b, 'a.example', $agreement, $relationship);
    $body = create('a.example'); unset($body->sequence); $id = admin($a, 'outbox/b.example', $body)->operation_id;
    $network->intercept = static function (string $domain, HttpRequest $request, HttpResponse $response): HttpResponse { if ($request->path() === '/oncf/v1/comments') { throw new ProtocolError(503, 'service_unavailable'); } return $response; };
    $a->outbox->tick(); $clock->time += 604800; $a->outbox->tick(); eq('recovery_required', section($a, 'outbox')->{'b.example|' . $id}->state);
    $network->intercept = null; admin($a, 'outbox/b.example/' . $id . '/recover'); $a->outbox->tick(); eq('complete', section($a, 'outbox')->{'b.example|' . $id}->state);
});

test('a transmitted delete cannot be abandoned by skip', static function (): void {
    $clock = new TestClock(); $network = new Network(); $a = app('a.example', $network, $clock); $b = app('b.example', $network, $clock); $agreement = Validation::newUuid(); $relationship = Validation::newUuid(); authorize($a, 'b.example', $agreement, $relationship); authorize($b, 'a.example', $agreement, $relationship);
    $body = create('a.example'); unset($body->sequence); admin($a, 'outbox/b.example', $body); $a->outbox->tick();
    $network->intercept = static function (string $domain, HttpRequest $request, HttpResponse $response): HttpResponse { if ($request->path() === '/oncf/v1/deletions') { throw new ProtocolError(503, 'service_unavailable'); } return $response; };
    $delete = operation('delete', 2, 'c@a.example'); unset($delete->sequence); admin($a, 'outbox/b.example', $delete); $a->outbox->tick();
    $skip = operation('skip', 3, 'c@a.example'); unset($skip->sequence); $skipId = admin($a, 'outbox/b.example', $skip)->operation_id; $a->outbox->tick();
    $item = section($a, 'outbox')->{'b.example|' . $skipId}; eq('delete_requires_recovery', $item->last_error); eq(false, isset($item->body->sequence));
});
test('approval at the exact deadline durably expires the request', static function (): void {
    $clock = new TestClock(); $app = app(clock: $clock); $agreement = Validation::newUuid(); admin($app, 'peers/origin.example/rules', rules($agreement)); $original = request('federation.request'); negotiate($app, $original); $clock->time += 2592000;
    $response = $app->handle(new HttpRequest('POST', '/admin/oncf/negotiations/origin.example/' . $original->operation_id . '/accept', ['Authorization' => 'Bearer test-secret'], Json::encode(Json::object(['agreement_id' => $agreement]))));
    eq(409, $response->status); eq('expired', section($app, 'negotiations')->{'origin.example|' . $original->operation_id}->state);
});
test('pre-authorization IP restrictions apply during manual review', static function (): void {
    $network = new Network(); $a = app('origin.example', $network); $b = app('receiver.example', $network); $input = rules(Validation::newUuid()); $input->source_ips = ['192.0.2.0/24']; $input->ip_scope = ['federation-requests']; admin($b, 'peers/origin.example/rules', $input);
    eq('source_ip_not_allowed', $a->client->send('receiver.example', 'federation_requests', request('federation.request'))->body->code); eq(0, count(get_object_vars(section($b, 'negotiations'))));
});
test('revoked key status survives later discovery reactivation attempts', static function (): void {
    $clock = new TestClock(); $network = new Network(); $a = app('a.example', $network, $clock); $b = app('b.example', $network, $clock);
    eq($b->identity->public, $a->discovery->key('b.example', 'ed25519-1'));
    $network->intercept = static function (string $domain, HttpRequest $request, HttpResponse $response): HttpResponse { if ($domain === 'b.example' && $request->method === 'GET') { $body = Json::parse($response->body); $body->public_keys[0]->status = 'revoked'; $response->body = Json::encode($body); } return $response; };
    $a->discovery->remote('b.example', true); raises(static fn() => $a->discovery->key('b.example', 'ed25519-1'), 'invalid_signature');
    $network->intercept = null; $a->discovery->remote('b.example', true); raises(static fn() => $a->discovery->key('b.example', 'ed25519-1'), 'invalid_signature');
});
test('reusing a key ID with different key material is rejected', static function (): void {
    $network = new Network(); $a = app('a.example', $network); $b = app('b.example', $network); $a->discovery->remote('b.example');
    $replacement = Crypto::encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
    $network->intercept = static function (string $domain, HttpRequest $request, HttpResponse $response) use ($replacement): HttpResponse { if ($domain === 'b.example' && $request->method === 'GET') { $body = Json::parse($response->body); $body->public_keys[0]->public_key = $replacement; $response->body = Json::encode($body); } return $response; };
    raises(static fn() => $a->discovery->remote('b.example', true), 'invalid_signature');
});
test('unknown keys trigger discovery refresh before rejection', static function (): void {
    $network = new Network(); $a = app('a.example', $network); $b = app('b.example', $network); $a->discovery->remote('b.example'); $before = count($network->calls);
    raises(static fn() => $a->discovery->key('b.example', 'unknown'), 'invalid_signature'); eq($before + 1, count($network->calls));
});
test('renewal requires new agreement and relationship identities', static function (): void {
    $app = app(); $agreement = Validation::newUuid(); $relationship = Validation::newUuid(); authorize($app, 'origin.example', $agreement, $relationship); admin($app, 'peers/origin.example/revoke');
    raises(static fn() => $app->store->transaction(fn(object $state) => $app->peers->rules($state, 'origin.example', rules($agreement))), 'agreement_mismatch');
    $newAgreement = Validation::newUuid(); admin($app, 'peers/origin.example/rules', rules($newAgreement));
    raises(static fn() => $app->store->transaction(fn(object $state) => $app->peers->activate($state, 'origin.example', $relationship, $newAgreement, false)), 'federation_request_closed');
});
test('pending delivery blocks later changes while deletions remain eligible', static function (): void {
    $clock = new TestClock(); $network = new Network(); $a = app('a.example', $network, $clock); $b = app('b.example', $network, $clock); $agreement = Validation::newUuid(); $relationship = Validation::newUuid(); authorize($a, 'b.example', $agreement, $relationship); authorize($b, 'a.example', $agreement, $relationship);
    $first = create('a.example'); unset($first->sequence); admin($a, 'outbox/b.example', $first); $a->outbox->tick();
    $a->store->transaction(static fn(object $state) => Store::section($state, 'outbound_sequences')->{'b.example|c@a.example'} = 2);
    $third = update(3, 'a.example'); unset($third->sequence); $thirdId = admin($a, 'outbox/b.example', $third)->operation_id; $a->outbox->tick(); eq('pending', section($a, 'outbox')->{'b.example|' . $thirdId}->state);
    $fourth = update(4, 'a.example'); unset($fourth->sequence); $fourthId = admin($a, 'outbox/b.example', $fourth)->operation_id; $a->outbox->tick(); eq(false, isset(section($a, 'outbox')->{'b.example|' . $fourthId}->body->sequence));
    $delete = operation('delete', 5, 'c@a.example'); unset($delete->sequence); admin($a, 'outbox/b.example', $delete); $a->outbox->tick(); eq(0, count(get_object_vars(section($b, 'comments')))); eq('superseded', section($a, 'outbox')->{'b.example|' . $thirdId}->state);
});

test('opaque extension objects preserve control-character keys through persistence', static function (): void {
    $app = app(); authorize($app); process($app, create()); $third = update(3); $third->x_opaque = Json::parse('{"\u0000":1,"0":{},"a":[]}');
    eq('{"\\u0000":1,"0":{},"a":[]}', Json::canonical($third->x_opaque)); eq(Json::canonical($third->x_opaque), Json::canonical(Json::copy($third->x_opaque)));
    eq(202, process($app, $third)->http); process($app, update(2)); eq('success', process($app, $third)->body->code);
    raises(static fn() => Json::parse('{"\u0000":1,"\u0000":2}'), 'invalid_request');
});

foreach (['rules', 'revoke'] as $action) {
    test('deadline precedes administrative ' . $action . ' withdrawal', static function () use ($action): void {
        $clock = new TestClock(); $app = app(clock: $clock); $agreement = Validation::newUuid(); admin($app, 'peers/origin.example/rules', rules($agreement)); $original = request('federation.request'); negotiate($app, $original); admin($app, 'negotiations/origin.example/' . $original->operation_id . '/accept', Json::object(['agreement_id' => $agreement])); $clock->time += 2592000;
        admin($app, 'peers/origin.example/' . $action, $action === 'rules' ? rules(Validation::newUuid()) : new \stdClass()); eq('expired', negotiate($app, $original)->body->request_state);
    });
}

$failed = 0;
foreach ($tests as $name => $action) {
    try {
        $action();
        echo 'PASS ' . $name . PHP_EOL;
    } catch (\Throwable $e) {
        $failed++;
        fwrite(STDERR, 'FAIL ' . $name . ': ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL);
    }
}
echo count($tests) . ' tests, ' . $failed . ' failures' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
