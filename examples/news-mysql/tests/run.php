<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require __DIR__ . '/ProtocolSupport.php';

use Demo\{Site, Worker};
use Oncf\{Application, Config, HttpRequest, Json, Store};
use Oncf\Tests\{Network, TestClock};
use function Oncf\Tests\{eq, ok, section};

$network = new Network();
$clock = new TestClock();
$mysql = getenv('DEMO_TEST_MYSQL_DSN') ?: '';
$connections = [];
$make = function (string $domain) use ($network, $clock, $mysql, &$connections): Application {
    $config = new Config();
    $config->domain = $domain;
    $config->database = ':memory:';
    $config->adminToken = str_repeat('t', 48);
    $config->testingAutoApprove = true;
    foreach (['supports_images', 'supports_videos', 'supports_links', 'supports_vote_updates'] as $name) {
        $config->capabilities[$name] = false;
    }
    $store = null;
    if ($mysql !== '') {
        // The supplied DSN must contain {node}; tests only use disposable databases.
        if (!str_contains($mysql, '{node}')) {
            throw new RuntimeException('DEMO_TEST_MYSQL_DSN must contain {node}; use two empty test databases.');
        }
        $pdo = new PDO(str_replace('{node}', explode('.', $domain)[0], $mysql), getenv('DEMO_TEST_MYSQL_USER') ?: 'root', getenv('DEMO_TEST_MYSQL_PASSWORD') ?: '');
        $connections[$domain] = $pdo;
        $store = new Store('', $pdo);
        $store->transaction(static function (object $state): void {
            if (get_object_vars($state) !== []) {
                throw new RuntimeException('Test database is not empty. Refusing to overwrite state.');
            }
        });
    }
    $app = new Application($config, $clock, $network, $store);
    $network->apps[$domain] = $app;
    return $app;
};

$a = $make('a.example');
$b = $make('b.example');
$sa = new Site($a);
$sb = new Site($b);
$wa = new Worker($a);
$wb = new Worker($b);
$alice = Site::visitor();
$bob = Site::visitor();
ok($alice->id !== $bob->id, 'Anonymous identities differ');
$url = 'https://news.example/story?utm_source=demo';
$news = $sa->submit($alice, ['action' => 'news', 'url' => $url, 'title' => 'A news article'], '198.51.100.1');
eq(Site::newsId('https://news.example/story'), $news, 'Canonical news matching');
$sa->submit($alice, ['action' => 'comment', 'news' => $news, 'content' => '<script>alert(1)</script> Hello'], '198.51.100.1');
$original = array_values(get_object_vars(section($a, 'demo_comments')))[0];

// Reuse the production client, discovery, signatures, nonce checks and MySQL transactions.
$wa->admin('requests/b.example/start');
$wa->tick();
$request = array_values(get_object_vars(section($b, 'negotiations')))[0];
eq('accepted', $request->state, 'Automatic approval');
eq(false, $b->peers->authorized(section($b, 'peers')->{'a.example'}), 'Approval alone must not authorize');
// Polls return the same decision/ID, rather than inventing a new agreement.
$agreement = $request->agreement_id;
$clock->time += 61;
for ($i = 0; $i < 5; $i++) {
    $wa->tick();
    $wb->tick();
    $clock->time += 61;
}
eq($agreement, section($b, 'peers')->{'a.example'}->agreement_id);
eq(true, section($a, 'peers')->{'b.example'}->outgoing, 'A outgoing enabled');
eq(true, section($b, 'peers')->{'a.example'}->outgoing, 'B outgoing enabled');
eq($original->content, section($b, 'comments')->{$original->id}->content, 'Existing comments backfilled');
ok(isset($sb->view()->news->{$news}), 'Remote comment opens a discussion');

try {
    $sb->submit($bob, ['action' => 'comment', 'news' => $news, 'parent' => $original->id, 'content' => 'Disallowed reply'], '198.51.100.2');
    throw new RuntimeException('Cross-origin reply was allowed');
} catch (InvalidArgumentException $expected) {}
$sb->submit($bob, ['action' => 'comment', 'news' => $news, 'content' => 'Comment from B'], '198.51.100.2');
$wb->tick();
$reply = array_values(get_object_vars(section($b, 'demo_comments')))[0];
eq('Comment from B', section($a, 'comments')->{$reply->id}->content, 'B comment received');
$sa->submit($alice, ['action' => 'comment', 'news' => $news, 'parent' => $original->id, 'content' => 'Local reply'], '198.51.100.1');
$wa->tick();
eq(2, count(get_object_vars(section($b, 'comments'))), 'Same-origin reply federated');

try {
    $sa->submit($bob, ['action' => 'delete', 'news' => $news, 'comment' => $original->id], '198.51.100.2');
    throw new RuntimeException('Another visitor deleted a comment');
} catch (InvalidArgumentException $expected) {}
$sa->submit($alice, ['action' => 'edit', 'news' => $news, 'comment' => $original->id, 'content' => 'Edited text'], '198.51.100.1');
$wa->tick();
eq('Edited text', section($b, 'comments')->{$original->id}->content, 'Edit federated');
$sa->submit($alice, ['action' => 'delete', 'news' => $news, 'comment' => $original->id], '198.51.100.1');
$wa->tick();
ok(!isset(section($b, 'comments')->{$original->id}), 'Delete federated');
ok(!isset(section($a, 'demo_comments')->{$original->id}->content), 'Local deleted payload erased');
eq(true, section($b, 'streams')->{$original->id}->deleted, 'Durable tombstone');

// Re-establishing consent preserves stream history and catches up offline changes.
$wa->admin('peers/b.example/revoke');
$wb->admin('peers/a.example/revoke');
$ownReply = array_values(array_filter(get_object_vars(section($a, 'demo_comments')), static fn(object $c): bool => !($c->deleted ?? false)))[0];
$sa->submit($alice, ['action' => 'edit', 'news' => $news, 'comment' => $ownReply->id, 'content' => 'Edited while unlinked'], '198.51.100.1');
$sb->submit($bob, ['action' => 'delete', 'news' => $news, 'comment' => $reply->id], '198.51.100.2');
$wa->admin('requests/b.example/start');
for ($i = 0; $i < 6; $i++) {
    $wa->tick();
    $wb->tick();
    $clock->time += 61;
}
eq('Edited while unlinked', section($b, 'comments')->{$ownReply->id}->content, 'Renewal catches up edits');
ok(!isset(section($a, 'comments')->{$reply->id}), 'Renewal catches up deletion');
ok(section($b, 'peers')->{'a.example'}->agreement_id !== $agreement, 'Renewal uses a new agreement');

try {
    $a->store->transaction(static function (object $state): void {
        $state->rollback_probe = true;
        throw new RuntimeException('rollback');
    });
} catch (RuntimeException $expected) {}
eq(false, $a->store->transaction(static fn(object $state): bool => isset($state->rollback_probe)), 'Rollback is atomic');
for ($i = 0; $i < 30; $i++) {
    $sa->submit($alice, ['action' => 'news', 'url' => $url, 'title' => 'Duplicate'], '198.51.100.99');
}
try {
    $sa->submit(Site::visitor(), ['action' => 'news', 'url' => $url, 'title' => 'Duplicate'], '198.51.100.99');
    throw new RuntimeException('New session bypassed address limit');
} catch (InvalidArgumentException $expected) {}

// Unsigned requests cannot use automatic approval to acquire authorization.
$bad = $b->handle(new HttpRequest('POST', '/oncf/v1/federation-requests', ['Content-Type' => 'application/json'], '{}'));
ok($bad->status >= 400, 'Unsigned negotiation rejected');
if ($connections !== []) {
    $pdo = $connections['a.example'];
    $again = new Store('', new PDO(str_replace('{node}', 'a', $mysql), getenv('DEMO_TEST_MYSQL_USER') ?: 'root', getenv('DEMO_TEST_MYSQL_PASSWORD') ?: ''));
    $restored = new Application($a->config, $clock, $network, $again);
    eq($a->identity->public, $restored->identity->public, 'Identity survives reconnection');
    eq(true, section($restored, 'demo_comments')->{$original->id}->deleted, 'Local deletion survives reconnection');
    $pdo->query("SELECT GET_LOCK('oncf-demo-test-lock', 0)")->fetchColumn();
    $other = new PDO(str_replace('{node}', 'a', $mysql), getenv('DEMO_TEST_MYSQL_USER') ?: 'root', getenv('DEMO_TEST_MYSQL_PASSWORD') ?: '');
    eq(0, (int) $other->query("SELECT GET_LOCK('oncf-demo-test-lock', 0)")->fetchColumn(), 'Worker lease excludes a second connection');
    $pdo->query("SELECT RELEASE_LOCK('oncf-demo-test-lock')");
}
echo 'OK · PHP ' . PHP_VERSION . ' · ' . ($mysql !== '' ? 'MySQL' : 'SQLite') . ' · two signed nodes, auto approval, confirmation, backfill, replies, edits, deletion, ownership, rollback and rate limit.' . PHP_EOL;
