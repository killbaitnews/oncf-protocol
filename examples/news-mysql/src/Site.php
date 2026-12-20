<?php
declare(strict_types=1);

namespace Demo;

use Oncf\{Admin, Application, Json, Store, Validation};

final class Site
{
    public function __construct(public readonly Application $app) {}

    public static function visitor(): object
    {
        $animals = ['Lynx', 'Otter', 'Owl', 'Fox', 'Dolphin', 'Koala', 'Blackbird', 'Badger'];
        return (object) ['id' => Validation::newUuid(), 'name' => $animals[random_int(0, count($animals) - 1)] . '-' . bin2hex(random_bytes(3))];
    }

    public static function newsId(string $url): string
    {
        return hash('sha256', Validation::newsUrl($url));
    }

    private static function text(string $value, int $max): string
    {
        $value = trim($value);
        if ($value === '' || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $max) {
            throw new \InvalidArgumentException('Text is empty, too long, or has invalid encoding.');
        }
        return $value;
    }

    public function submit(object $visitor, array $input, string $address): string
    {
        return $this->app->store->transaction(function (object $state) use ($visitor, $input, $address): string {
            $action = $input['action'] ?? '';
            $now = $this->app->clock->now();
            $limits = Store::section($state, 'demo_limits');
            foreach ($limits as $key => $limit) {
                if ($limit->until <= $now) {
                    unset($limits->{$key});
                }
            }
            // Rotating the session does not reset the address-based limit. Raw IPs are not stored.
            $key = hash_hmac('sha256', $address, $this->app->identity->secret);
            $limit = $limits->{$key} ??= (object) ['until' => $now + 600, 'count' => 0];
            if ($limit->count >= 30) {
                throw new \InvalidArgumentException('Limit of 30 submissions per ten minutes.');
            }
            $limit->count++;
            $news = Store::section($state, 'demo_news');
            if ($action === 'news') {
                $url = Validation::newsUrl(trim($input['url'] ?? ''));
                $id = self::newsId($url);
                if (!isset($news->{$id})) {
                    $news->{$id} = (object) ['url' => $url, 'title' => self::text($input['title'] ?? '', 240), 'created_at' => $this->app->clock->timestamp()];
                }
                return $id;
            }
            $id = $input['news'] ?? '';
            // Received comments also create a local discussion, without fetching their URLs.
            $snapshot = $this->view($state);
            if (!isset($snapshot->news->{$id})) {
                throw new \InvalidArgumentException('The news article does not exist.');
            }
            $locals = Store::section($state, 'demo_comments');
            if ($action === 'comment') {
                $commentId = Validation::newUuid() . '@' . $this->app->config->domain;
                $comment = (object) [
                    'id' => $commentId, 'original_domain' => $this->app->config->domain,
                    'news_url' => $snapshot->news->{$id}->url,
                    'author_id' => $visitor->id, 'author_name' => $visitor->name,
                    'content' => self::text($input['content'] ?? '', 20000),
                    'published_at' => $this->app->clock->timestamp(), 'language' => 'en',
                    'comment_url' => 'https://' . $this->app->config->domain . '/?news=' . $id . '#c-' . hash('sha256', $commentId),
                ];
                if (($input['parent'] ?? '') !== '') {
                    $parent = $snapshot->comments->{$input['parent']} ?? null;
                    if ($parent === null || self::newsId($parent->news_url) !== $id) {
                        throw new \InvalidArgumentException('The parent comment does not exist for this article.');
                    }
                    if ($parent->original_domain !== $this->app->config->domain) {
                        throw new \InvalidArgumentException('ONCF only allows replies to comments from the same origin domain. Post a separate comment instead.');
                    }
                    $comment->in_reply_to = $parent->id;
                }
                Validation::comment($comment, true, '', $this->app->config->domain);
                $locals->{$commentId} = $comment;
                $this->exportNew($state);
            } elseif (in_array($action, ['edit', 'delete'], true)) {
                $commentId = $input['comment'] ?? '';
                $comment = $locals->{$commentId} ?? null;
                if ($comment === null || ($comment->deleted ?? false) || $comment->author_id !== $visitor->id || self::newsId($comment->news_url) !== $id) {
                    throw new \InvalidArgumentException('You can only change comments you posted in this session.');
                }
                if ($action === 'edit') {
                    $comment->content = self::text($input['content'] ?? '', 20000);
                    $comment->updated_at = $this->app->clock->timestamp();
                }
                if ($action === 'delete') {
                    // Keep the technical identity; erase visible content and attribution locally.
                    $locals->{$commentId} = (object) ['id' => $commentId, 'deleted' => true];
                }
                $this->exportNew($state);
            } else {
                throw new \InvalidArgumentException('Unknown action.');
            }
            return $id;
        });
    }

    public function exportNew(object $state): void
    {
        $exports = Store::section($state, 'demo_exports');
        foreach (Store::section($state, 'peers') as $domain => $peer) {
            if (!$this->app->peers->authorized($peer)) {
                continue;
            }
            foreach (Store::section($state, 'demo_comments') as $comment) {
                $key = $domain . '|' . $comment->id;
                $deleted = $comment->deleted ?? false;
                $fingerprint = $deleted ? 'deleted' : Json::fingerprint($comment);
                $known = isset($exports->{$key});
                if (($deleted && !$known) || ($known && $exports->{$key} === $fingerprint)) {
                    continue;
                }
                $type = $deleted ? 'delete' : ($known ? 'update' : 'create');
                $op = Admin::base($type);
                $op->comment_id = $comment->id;
                if ($type === 'create') {
                    $op->comment = Json::copy($comment);
                } elseif ($type === 'update') {
                    $op->update_type = 'content';
                    $op->comment = (object) ['id' => $comment->id, 'content' => $comment->content, 'updated_at' => $comment->updated_at ?? $comment->published_at];
                }
                $endpoint = match ($type) { 'create' => 'federation', 'update' => 'updates', 'delete' => 'deletions' };
                $this->app->outbox->enqueue($state, $domain, $op, $endpoint);
                $exports->{$key} = $fingerprint;
            }
        }
    }

    public function view(?object $state = null): object
    {
        if ($state === null) {
            return $this->app->store->transaction(fn(object $state): object => $this->view($state));
        }
        $news = Json::copy(Store::section($state, 'demo_news'));
        $comments = new \stdClass();
        foreach ([Store::section($state, 'demo_comments'), Store::section($state, 'comments')] as $source) {
            foreach ($source as $comment) {
                if ($comment->deleted ?? false) {
                    continue;
                }
                $id = self::newsId($comment->news_url);
                $news->{$id} ??= (object) ['url' => $comment->news_url, 'title' => $comment->news_url, 'created_at' => $comment->published_at];
                $comments->{$comment->id} = Json::copy($comment);
            }
        }
        return (object) ['news' => $news, 'comments' => $comments, 'peers' => Json::copy(Store::section($state, 'peers'))];
    }
}
