<?php
declare(strict_types=1);

/** Real HTTP federation between two separate WordPress roots and MySQL databases. */
if (getenv('ONCF_WP_TEST_ALLOW_INSTALL') !== '1') { throw new RuntimeException('Set ONCF_WP_TEST_ALLOW_INSTALL=1 for two fresh disposable installations.'); }
$nodes = []; $servers = []; $checks = 0;
$temporary = sys_get_temp_dir() . '/oncf-federation-' . bin2hex(random_bytes(6));
mkdir($temporary, 0700, true);
$trace = $temporary . '/wire.jsonl'; file_put_contents($trace, '');
foreach (['a', 'b'] as $name) {
    $root = realpath((string) getenv('ONCF_WP_NODE_' . strtoupper($name) . '_ROOT'));
    if (!$root || !is_file($root . '/wp-load.php')) { throw new RuntimeException('Set ONCF_WP_NODE_' . strtoupper($name) . '_ROOT to a fresh configured WordPress root.'); }
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!$socket) { throw new RuntimeException($error); }
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $nodes[$name] = ['root' => $root, 'domain' => 'node-' . $name . '.example', 'port' => $port];
}
if ($nodes['a']['root'] === $nodes['b']['root']) { throw new RuntimeException('Each node needs its own WordPress root.'); }
$routes = [];
foreach ($nodes as $node) { $routes[$node['domain']] = 'http://127.0.0.1:' . $node['port']; }
foreach ($nodes as $name => &$node) {
    $node['env'] = array_merge(getenv(), ['ONCF_FEDERATION_ROOT' => $node['root'], 'ONCF_FEDERATION_DOMAIN' => $node['domain'], 'ONCF_FEDERATION_ROUTES' => json_encode($routes), 'ONCF_FEDERATION_TRACE' => $trace]);
    if (!is_dir($node['root'] . '/wp-content/mu-plugins')) { mkdir($node['root'] . '/wp-content/mu-plugins'); }
    $loader = $node['root'] . '/wp-content/mu-plugins/oncf-federation-test.php';
    $loaderContent = '<?php require ' . var_export(__DIR__ . '/federation-transport.php', true) . ';';
    if (is_file($loader) && file_get_contents($loader) !== $loaderContent) { throw new RuntimeException('An unrelated test loader already exists.'); }
    file_put_contents($loader, $loaderContent);
}
unset($node);
function node(string $name, array $request): mixed {
    global $nodes;
    $process = proc_open([PHP_BINARY, __DIR__ . '/federation-node.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $nodes[$name]['env'], ['bypass_shell' => true]);
    if (!is_resource($process)) { throw new RuntimeException('Could not launch node CLI.'); }
    fwrite($pipes[0], json_encode($request, JSON_THROW_ON_ERROR)); fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]); fclose($pipes[1]); $errors = stream_get_contents($pipes[2]); fclose($pipes[2]); $exit = proc_close($process);
    if ($exit !== 0 || $errors !== '') { throw new RuntimeException($name . ' ' . $request['action'] . ': ' . $output . $errors); }
    try { return json_decode($output, true, 512, JSON_THROW_ON_ERROR); }
    catch (JsonException $error) { throw new RuntimeException('Unexpected node output: ' . $output, 0, $error); }
}
function check(bool $condition, string $message): void {
    global $checks; if (!$condition) { throw new RuntimeException($message); } ++$checks; echo 'PASS ' . $message . "\n";
}
function pump(int $rounds = 2): void { for ($i = 0; $i < $rounds; ++$i) { node('a', ['action' => 'worker']); node('b', ['action' => 'worker']); } }
function inspect(string $name, int $post): array { return node($name, ['action' => 'inspect', 'post' => $post]); }
function remote(array $state, string $origin): ?array { foreach ($state['comments'] as $comment) { if ($comment['remote'] === $origin) { return $comment; } } return null; }
function uuid(): string { $hex = bin2hex(random_bytes(16)); return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-a' . substr($hex, 17, 3) . '-' . substr($hex, 20); }
try {
    foreach ($nodes as $name => $config) { echo 'Environment ' . $name . ': ' . json_encode(node($name, ['action' => 'install'])) . "\n"; }
    foreach ($nodes as $name => $config) {
        $log = $temporary . '/' . $name . '.log';
        $servers[] = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $config['port'], '-t', $config['root'], __DIR__ . '/federation-router.php'], [['pipe', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes, null, $config['env'], ['bypass_shell' => true, 'create_no_window' => true]);
        fclose($pipes[0]);
        $ready = false;
        for ($i = 0; $i < 100; ++$i) { $socket = @stream_socket_client('tcp://127.0.0.1:' . $config['port'], $errno, $error, .1); if ($socket) { fclose($socket); $ready = true; break; } usleep(50000); }
        if (!$ready) { throw new RuntimeException('Development server did not start: ' . file_get_contents($log)); }
    }
    $agreement = uuid(); $relationship = uuid();
    foreach (['a' => 'b', 'b' => 'a'] as $name => $peer) {
        node($name, ['action' => 'admin', 'route' => 'peers/' . $nodes[$peer]['domain'] . '/rules', 'body' => ['agreement_id' => $agreement, 'links' => ['links_to_original_comment' => false, 'links_to_original_website' => false, 'links_to_original_author_profile' => false], 'source_ips' => [], 'ip_scope' => []]]);
        node($name, ['action' => 'admin', 'route' => 'peers/' . $nodes[$peer]['domain'] . '/activate', 'body' => ['agreement_id' => $agreement, 'relationship_id' => $relationship]]);
    }
    foreach (['a' => 'b', 'b' => 'a'] as $name => $peer) { node($name, ['action' => 'admin', 'route' => 'peers/' . $nodes[$peer]['domain'] . '/enable-outgoing', 'body' => new stdClass()]); }
    $news = 'https://news.example/shared';
    $a = node('a', ['action' => 'post', 'news' => $news . '?utm_source=a#top']);
    $b = node('b', ['action' => 'post', 'news' => $news, 'type' => 'page']);
    $other = node('b', ['action' => 'post', 'news' => 'https://news.example/unrelated']);
    $ca = node('a', ['action' => 'create', 'post' => $a, 'content' => 'First comment from A']);
    $originA = inspect('a', $a)['exports'][$ca]['id']; pump();
    $rb = remote(inspect('b', $b), $originA);
    check($rb !== null && $rb['content'] === 'First comment from A', 'A comment reaches the matching B page over signed HTTP.');
    check($rb['email'] === '' && $rb['ip'] === '', 'Private author email and IP are absent on the receiver.');
    check(count(inspect('b', $other)['comments']) === 0, 'Unrelated news URLs receive no comments.');
    node('b', ['action' => 'capture', 'id' => $rb['id']]); pump(3);
    check(count(inspect('b', $b)['exports']) === 0 && count(inspect('b', $b)['comments']) === 1, 'Imported insert hooks and repeated workers create no relay or duplicate.');
    node('a', ['action' => 'edit', 'id' => $ca, 'content' => 'Edited A: Unicode 😀 and apostrophe \'']); pump();
    $edited = remote(inspect('b', $b), $originA);
    check($edited['id'] === $rb['id'] && html_entity_decode($edited['content'], ENT_QUOTES | ENT_HTML5, 'UTF-8') === 'Edited A: Unicode 😀 and apostrophe \'', 'A edit updates the existing B projection with escaped native text.');
    $cb = node('b', ['action' => 'create', 'post' => $b, 'content' => 'First comment from B']);
    $originB = inspect('b', $b)['exports'][$cb]['id']; pump();
    $ra = remote(inspect('a', $a), $originB);
    check($ra !== null && $ra['content'] === 'First comment from B', 'B comment reaches the matching A post.');
    node('b', ['action' => 'edit', 'id' => $cb, 'content' => 'Edited B']); pump();
    check(remote(inspect('a', $a), $originB)['id'] === $ra['id'] && remote(inspect('a', $a), $originB)['content'] === 'Edited B', 'B edit preserves the A native comment ID.');
    $reply = node('a', ['action' => 'create', 'post' => $a, 'content' => 'A child', 'parent' => $ca]);
    $replyOrigin = inspect('a', $a)['exports'][$reply]['id']; pump();
    check(remote(inspect('b', $b), $replyOrigin)['parent'] === $rb['id'], 'Same-origin replies preserve native threading.');
    $foreignReply = node('b', ['action' => 'create', 'post' => $b, 'content' => 'Local-only cross-origin reply', 'parent' => $rb['id']]);
    check(!isset(inspect('b', $b)['exports'][$foreignReply]), 'Replies under a foreign origin remain local without creating loops.');
    node('a', ['action' => 'votes', 'id' => $ca, 'value' => 3]); pump();
    check(json_decode(remote(inspect('b', $b), $originA)['payload'], true)['upvotes'] === 3, 'Vote metadata changes travel through the update endpoint.');
    node('a', ['action' => 'delete', 'id' => $ca]); pump();
    $deleted = remote(inspect('b', $b), $originA);
    check($deleted['id'] === $rb['id'] && $deleted['content'] === 'Original comment deleted.' && $deleted['payload'] === '', 'A hard deletion erases B payload and retains its tombstone ID.');
    check(remote(inspect('b', $b), $replyOrigin)['parent'] === $rb['id'], 'Deleting a parent preserves remote reply threading.');
    check(inspect('a', $a)['exports'][$ca]['id'] === $originA, 'Deleting vote metadata does not create another origin ID.');
    check((inspect('a', $a)['exports'][$ca]['deleted'] ?? false) === true && !isset(inspect('a', $a)['exports'][$ca]['base']), 'A hard-deleted export stays deleted without attribution.');
    check(count(inspect('b', $b)['comments']) === 4, 'Hard deletion does not leak a recreated comment to the receiver.');
    node('b', ['action' => 'trash', 'id' => $cb]); pump();
    check(remote(inspect('a', $a), $originB)['content'] === 'Original comment deleted.', 'B trash propagates a deletion to A.');
    node('b', ['action' => 'delete', 'id' => $cb]); pump();
    check(inspect('b', $b)['exports'][$cb]['deleted'] === true, 'B hard deletion after trash remains idempotent.');
    $hold = node('b', ['action' => 'create', 'post' => $b, 'content' => 'Moderated B']);
    $holdOrigin = inspect('b', $b)['exports'][$hold]['id']; pump();
    node('b', ['action' => 'hold', 'id' => $hold]); pump();
    check(remote(inspect('a', $a), $holdOrigin)['payload'] === '', 'Withdrawing approval removes the remote payload.');
    node('b', ['action' => 'approve', 'id' => $hold]);
    $republished = inspect('b', $b)['exports'][$hold]['id']; pump();
    check($republished !== $holdOrigin && remote(inspect('a', $a), $republished)['content'] === 'Moderated B', 'Reapproval uses a fresh origin ID and cannot resurrect the deleted stream.');
    node('a', ['action' => 'import-policy', 'mode' => 'selected', 'languages' => ['es']]); pump();
    check(remote(inspect('a', $a), $republished)['status'] === '0', 'Selecting Spanish hides an existing English projection without rejecting its stream.');
    $spanish = node('b', ['action' => 'create', 'post' => $b, 'content' => 'Spanish language test']);
    node('b', ['action' => 'language', 'id' => $spanish, 'value' => 'es-MX']); $spanishOrigin = inspect('b', $b)['exports'][$spanish]['id']; pump();
    $spanishRemote = remote(inspect('a', $a), $spanishOrigin);
    check($spanishRemote !== null && $spanishRemote['status'] === '1', 'A Spanish base-language selection displays an es-MX comment from B.');
    node('b', ['action' => 'language', 'id' => $spanish, 'value' => 'en-GB']); pump();
    check(remote(inspect('a', $a), $spanishOrigin)['id'] === $spanishRemote['id'] && remote(inspect('a', $a), $spanishOrigin)['status'] === '0', 'A signed language edit hides the same native comment without a duplicate.');
    node('b', ['action' => 'delete', 'id' => $spanish]); pump();
    check(remote(inspect('a', $a), $spanishOrigin)['payload'] === '' && inspect('a', $a)['streams'][$spanishOrigin]['deleted'] === true, 'Deleting a language-filtered comment still erases payload and permanently deletes its stream.');
    node('a', ['action' => 'import-policy', 'mode' => 'all', 'languages' => []]); pump();
    check(remote(inspect('a', $a), $republished)['status'] === '1' && remote(inspect('a', $a), $spanishOrigin)['content'] === 'Original comment deleted.', 'All languages restores eligible English content without resurrecting deleted comments.');
    $before = [inspect('a', $a), inspect('b', $b)]; $wireBefore = count(file($trace));
    foreach ([['a', $ra['id']], ['b', $rb['id']]] as [$name, $id]) { node($name, ['action' => 'capture', 'id' => $id]); }
    pump(5); $after = [inspect('a', $a), inspect('b', $b)];
    check($before === $after, 'Five additional worker rounds leave comments, operations, exports and streams unchanged.');
    check(count(file($trace)) === $wireBefore, 'Quiescent workers send no HTTP requests: no feedback loops or retries.');
    check(count($after[0]['outbox']) === 0 && count($after[1]['outbox']) === 0, 'Both durable outboxes drain completely.');
    $paths = array_map(static fn(string $line): string => json_decode($line, true)[2], file($trace));
    foreach (['/.well-known/oncf.json', '/oncf/v1/comments', '/oncf/v1/updates', '/oncf/v1/deletions'] as $path) { check(in_array($path, $paths, true), 'Real HTTP exercised ' . $path . '.'); }
    echo $checks . " federation checks passed. Wire log: " . $trace . "\n";
} finally {
    foreach ($servers as $server) { if (is_resource($server)) { proc_terminate($server); proc_close($server); } }
    echo 'Test logs: ' . $temporary . "\n";
}
