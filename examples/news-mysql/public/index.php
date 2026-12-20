<?php
declare(strict_types=1);

use Demo\Site;
use Oncf\{Config, HttpRequest, Outcome, ProtocolError};

require dirname(__DIR__) . '/bootstrap.php';

try {
    [$app, , $settings] = demo_runtime();
} catch (Throwable $e) {
    error_log('ONCF demo configuration: ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Site not configured. See README.md and run php bin/site.php check.');
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/.well-known/oncf.json' || str_starts_with($path ?? '', '/oncf/') || str_starts_with($path ?? '', '/admin/oncf/')) {
    $request = new HttpRequest($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/',
        function_exists('getallheaders') ? getallheaders() : [], file_get_contents('php://input', false, null, 0, 1048577) ?: '', $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    try {
        $request->source = $app->source($request->source, $request->headers['x-forwarded-for'][0] ?? null);
        $response = $app->handle($request);
    } catch (ProtocolError $e) {
        $response = $app->gateway->signed($request, 'unknown', Outcome::error($e->http, $e->protocolCode));
    }
    http_response_code($response->status);
    foreach ($response->headers as $name => $values) {
        foreach (is_array($values) ? $values : [$values] as $value) {
            header($name . ': ' . $value, false);
        }
    }
    echo $response->body;
    exit;
}
if ($path !== '/') {
    http_response_code(404);
    exit('Not found');
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
session_name('oncf_demo');
session_start(['use_strict_mode' => true, 'cookie_httponly' => true, 'cookie_secure' => true, 'cookie_samesite' => 'Lax']);
$_SESSION['visitor'] ??= Site::visitor();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$visitor = $_SESSION['visitor'];
$csrf = $_SESSION['csrf'];
$site = new Site($app);
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 100000 || !is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) {
            throw new InvalidArgumentException('The form has expired or is too large. Reload the page.');
        }
        foreach ($_POST as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('Invalid form.');
            }
        }
        $address = $app->source($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null);
        $id = $site->submit($visitor, $_POST, $address);
        session_write_close();
        header('Location: /?news=' . $id, true, 303);
        exit;
    } catch (InvalidArgumentException|ProtocolError $e) {
        http_response_code(400);
        $error = $e instanceof ProtocolError ? 'Invalid input: check the HTTPS URL and comment.' : $e->getMessage();
    }
}
session_write_close();
$view = $site->view();
$selected = is_string($_GET['news'] ?? null) ? $_GET['news'] : '';
if ($selected !== '' && !isset($view->news->{$selected})) {
    http_response_code(404);
    $error = 'The news article does not exist.';
}
function h(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hidden(string $name, string $value): void { echo '<input type="hidden" name="' . h($name) . '" value="' . h($value) . '">'; }
function fields(string $action, string $news = ''): void { global $csrf; hidden('csrf', $csrf); hidden('action', $action); hidden('news', $news); }
$articles = get_object_vars($view->news);
uasort($articles, static fn(object $a, object $b): int => strcmp($b->created_at, $a->created_at));
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($settings['title'] ?? 'News · ONCF') ?></title><link rel="stylesheet" href="/style.css"></head>
<body><header><a class="brand" href="/">News<span>ONCF / test node</span></a><p>Your name: <strong><?= h($visitor->name) ?></strong><br><small>No registration · session identity</small></p></header>
<main><aside class="notice">This node automatically accepts valid federation requests. Comments are shared with linked nodes, which may be public. Do not post sensitive information. <a href="#nodes">View nodes</a>.</aside>
<?php if ($error !== ''): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif ?>
<?php if (isset($view->news->{$selected})): $article = $view->news->{$selected}; ?>
<p><a href="/">← All news</a></p><article class="story"><p class="eyebrow">FEDERATED DISCUSSION</p><h1><?= h($article->title) ?></h1><a href="<?= h($article->url) ?>" rel="nofollow noopener noreferrer">Read the original article ↗</a></article>
<section><h2>Comments</h2><p class="muted">Your name and comment text will be sent to linked nodes. Keep this session to edit or delete your comments.</p>
<form method="post"><?php fields('comment', $selected) ?><label for="content">Your comment</label><textarea id="content" name="content" maxlength="20000" required rows="4"></textarea><button>Post comment</button></form>
<?php
$comments = array_filter(get_object_vars($view->comments), static fn(object $c): bool => Site::newsId($c->news_url) === $selected);
uasort($comments, static fn(object $a, object $b): int => strcmp($a->published_at, $b->published_at));
foreach ($comments as $comment):
    $local = $comment->original_domain === $app->config->domain;
    $peer = $view->peers->{$comment->original_domain} ?? new stdClass();
    $links = $local ? (object) $app->config->capabilities : ($peer->links ?? new stdClass());
?>
<article class="comment" id="c-<?= hash('sha256', $comment->id) ?>"><div class="meta"><strong><?= h($comment->author_name) ?></strong><span>from <?= h($comment->original_domain) ?></span><time><?= h($comment->published_at) ?></time></div>
<?php if (isset($comment->in_reply_to)): ?>
<p class="muted"><?php if (isset($comments[$comment->in_reply_to])): ?><a href="#c-<?= hash('sha256', $comment->in_reply_to) ?>">In reply to <?= h($comments[$comment->in_reply_to]->author_name) ?></a><?php else: ?>In reply to a deleted or unavailable comment<?php endif ?></p>
<?php endif ?>
<div class="content"><?= nl2br(h($comment->content)) ?></div>
<p class="muted"><?php if (isset($comment->updated_at)): ?>Edited · <?php endif ?>
<?php if (($links->links_to_original_comment ?? false) && isset($comment->comment_url)): ?><a href="<?= h($comment->comment_url) ?>" rel="nofollow noopener noreferrer">Original comment</a> · <?php endif ?>
<?php if ($links->links_to_original_website ?? false): ?><a href="https://<?= h($comment->original_domain) ?>/" rel="nofollow noopener noreferrer">Origin website</a><?php endif ?></p>
<?php if ($local): ?><details><summary>Reply</summary><form method="post"><?php fields('comment', $selected); hidden('parent', $comment->id) ?><label>Reply<textarea name="content" maxlength="20000" required rows="3"></textarea></label><button>Reply</button></form></details><?php else: ?><p class="muted">To reply in a thread from another domain, visit its origin website.</p><?php endif ?>
<?php if ($local && $comment->author_id === $visitor->id): ?>
<details><summary>Edit my comment</summary><form method="post"><?php fields('edit', $selected); hidden('comment', $comment->id) ?><label>Text<textarea name="content" maxlength="20000" required rows="3"><?= h($comment->content) ?></textarea></label><button>Save changes</button></form></details>
<form class="delete" method="post"><?php fields('delete', $selected); hidden('comment', $comment->id) ?><button class="subtle">Delete my comment</button></form>
<?php endif ?></article>
<?php endforeach; if ($comments === []): ?><p class="muted">No comments yet. Start the discussion.</p><?php endif ?></section>
<?php else: ?>
<div class="intro"><p class="eyebrow">ONE LINK, MANY CONVERSATIONS</p><h1>Share a news article.<br>Connect the comments.</h1><p>A small site for testing ONCF between independent websites.</p></div>
<section><h2>Submit a news article</h2><form method="post"><?php fields('news') ?><label for="title">Headline</label><input id="title" name="title" maxlength="240" required><label for="url">Original URL (HTTPS)</label><input id="url" name="url" type="url" maxlength="2048" placeholder="https://…" required><button>Share article</button></form></section>
<section><h2>Latest news</h2><?php foreach ($articles as $id => $article): ?><article class="news"><h3><a href="/?news=<?= h($id) ?>"><?= h($article->title) ?></a></h3><p class="muted"><?= h(parse_url($article->url, PHP_URL_HOST) ?: '') ?> · <?= count(array_filter(get_object_vars($view->comments), static fn(object $c): bool => Site::newsId($c->news_url) === $id)) ?> comments</p></article><?php endforeach; if ($articles === []): ?><p class="muted">Share the first link to get started.</p><?php endif ?></section>
<?php endif ?>
<section id="nodes"><h2>Linked nodes</h2><p class="muted">This list may grow automatically. Shared copies may remain on other sites; deletion requests are sent through federation and depend on those sites being available.</p><ul>
<?php $active = 0; foreach ($view->peers as $domain => $peer): if (!$app->peers->authorized($peer)) { continue; } $active++; ?><li><?= h($domain) ?> · <?= ($peer->outgoing ?? false) ? 'sending enabled' : 'sending paused' ?> · <?= $app->peers->accepting($peer) ? 'receiving' : 'receiving paused' ?></li><?php endforeach ?>
<?php if ($active === 0): ?><li>No linked nodes yet.</li><?php endif ?></ul></section>
</main><footer>ONCF <?= h(Config::VERSION) ?> · Automatic approval for testing; a deviation from the manual approval requirement. <a href="/.well-known/oncf.json">Discovery JSON</a></footer></body></html>
