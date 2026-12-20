<?php
declare(strict_types=1);

namespace Oncf\Tests;

use Oncf\Application;
use Oncf\Clock;
use Oncf\Config;
use Oncf\Crypto;
use Oncf\HttpRequest;
use Oncf\HttpResponse;
use Oncf\Json;
use Oncf\ProtocolError;
use Oncf\Store;
use Oncf\Transport;
use Oncf\Validation;

final class TestClock extends Clock
{
    public int $time = 1797328801;

    public function now(): int
    {
        return $this->time;
    }
}

/** In-memory network changes only routing; real discovery and signature verification still run. */
final class Network implements Transport
{
    public array $apps = [];
    public array $calls = [];
    public ?\Closure $intercept = null;

    public function exchange(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        $parts = parse_url($url);
        $domain = $parts['host'];
        $target = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $request = new HttpRequest($method, $target, $headers, $body ?? '', '198.51.100.10');
        $this->calls[] = [$domain, $request];
        $response = ($this->apps[$domain] ?? throw new ProtocolError(503, 'service_unavailable'))->handle($request);
        return $this->intercept === null ? $response : ($this->intercept)($domain, $request, $response);
    }
}

function eq(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(($message === '' ? 'Assertion failed' : $message) . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function ok(bool $condition, string $message = 'Assertion failed'): void
{
    eq(true, $condition, $message);
}

function raises(callable $action, string $code): void
{
    try {
        $action();
    } catch (ProtocolError $e) {
        eq($code, $e->protocolCode);
        return;
    }
    throw new \RuntimeException('Expected ProtocolError ' . $code);
}

function app(string $domain = 'receiver.example', ?Network $network = null, ?TestClock $clock = null, string $database = ':memory:'): Application
{
    $config = new Config();
    $config->domain = $domain;
    $config->database = $database;
    $config->adminToken = 'test-secret';
    $app = new Application($config, $clock ?? new TestClock(), $network ?? new Network());
    if ($network !== null) {
        $network->apps[$domain] = $app;
    }
    return $app;
}

function rules(string $agreement): object
{
    return Json::object(['agreement_id' => $agreement, 'links' => Json::object(array_fill_keys(Config::LINKS, false)), 'source_ips' => [], 'ip_scope' => []]);
}

function authorize(Application $app, string $domain = 'origin.example', ?string $agreement = null, ?string $relationship = null): void
{
    $app->store->transaction(function (object $state) use ($app, $domain, $agreement, $relationship): void {
        $agreement ??= Validation::newUuid();
        $app->peers->rules($state, $domain, rules($agreement));
        $app->peers->activate($state, $domain, $relationship ?? Validation::newUuid(), $agreement, true);
    });
}

function operation(string $type, int $sequence, string $id = 'c@origin.example'): object
{
    return Json::object(['protocol_version' => Config::VERSION, 'operation' => $type, 'operation_id' => Validation::newUuid(), 'comment_id' => $id, 'sequence' => $sequence]);
}

function create(string $domain = 'origin.example', string $local = 'c'): object
{
    $id = $local . '@' . $domain;
    $op = operation('create', 1, $id);
    $op->comment = Json::object(['id' => $id, 'original_domain' => $domain, 'news_url' => 'https://NEWS.example/a/?utm_source=test&x=1#fragment', 'author_id' => 'opaque', 'author_name' => 'Author', 'content' => "Hello\nworld", 'published_at' => '2026-12-15T09:00:00Z', 'language' => 'en']);
    return $op;
}

function update(int $sequence, string $domain = 'origin.example'): object
{
    $op = operation('update', $sequence, 'c@' . $domain);
    $op->update_type = 'content';
    $op->comment = Json::object(['id' => $op->comment_id, 'content' => 'edit-' . $sequence, 'updated_at' => '2026-12-15T10:00:00Z']);
    return $op;
}

function process(Application $app, object $op): \Oncf\Outcome
{
    return $app->store->transaction(fn(object $state): \Oncf\Outcome => $app->operations->process($state, 'origin.example', $op));
}

function section(Application $app, string $name): object
{
    return $app->store->transaction(static fn(object $state): object => Json::copy(Store::section($state, $name)));
}

function admin(Application $app, string $route, object $input = new \stdClass(), string $method = 'POST'): object
{
    $response = $app->handle(new HttpRequest($method, '/admin/oncf/' . $route, ['Authorization' => 'Bearer test-secret', 'Content-Type' => 'application/json'], Json::encode($input)));
    $body = Json::parse($response->body);
    if ($response->status !== 200) {
        throw new \RuntimeException('Admin ' . $route . ' failed: ' . $response->body);
    }
    return $body;
}

function request(string $type, string $domain = 'origin.example'): object
{
    return Json::object(['protocol_version' => Config::VERSION, 'operation' => $type, 'operation_id' => Validation::newUuid(), 'requesting_domain' => $domain, 'target_domain' => 'receiver.example']);
}

function negotiate(Application $app, object $op): \Oncf\Outcome
{
    return $app->store->transaction(fn(object $state): \Oncf\Outcome => $app->negotiations->handle($state, 'origin.example', $op));
}
