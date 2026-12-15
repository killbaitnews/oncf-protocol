<?php
declare(strict_types=1);

// Test-only subprocess bridge. Production transports never receive a loopback bypass.
require dirname(__DIR__, 2) . '/php/bootstrap.php';

$packet = json_decode(stream_get_contents(STDIN), false, 128, JSON_THROW_ON_ERROR);
$config = new Oncf\Config();
$config->domain = 'php.example';
$config->database = $packet->database;
$clock = new class($packet->time) extends Oncf\Clock {
    public function __construct(private int $time) {}
    public function now(): int { return $this->time; }
};
$transport = new class($packet->discovery) implements Oncf\Transport {
    public function __construct(private object $document) {}
    public function exchange(string $method, string $url, array $headers, ?string $body): Oncf\HttpResponse
    {
        if ($method !== 'GET' || $url !== 'https://' . $this->document->domain . '/.well-known/oncf.json') {
            throw new Oncf\ProtocolError(503, 'service_unavailable');
        }
        return new Oncf\HttpResponse(200, ['Content-Type' => 'application/json'], Oncf\Json::encode($this->document));
    }
};
$app = new Oncf\Application($config, $clock, $transport);
if ($packet->action === 'configure') {
    $app->store->transaction(function (object $state) use ($app, $packet): void {
        $app->peers->rules($state, 'python.example', $packet->rules);
        $app->peers->activate($state, 'python.example', $packet->relationship, $packet->rules->agreement_id, true);
    });
    echo '{}';
} elseif ($packet->action === 'sign') {
    $body = $packet->operation;
    $path = $packet->path;
    $raw = Oncf\Json::encode($body);
    $id = Oncf\Validation::newUuid();
    $nonce = Oncf\Crypto::encode(random_bytes(24));
    $hash = hash('sha256', $raw);
    $timestamp = $clock->timestamp();
    $headers = ['Content-Type' => 'application/json', 'ONCF-Domain' => 'php.example', 'ONCF-Key-Id' => 'ed25519-1', 'ONCF-Request-Id' => $id, 'ONCF-Timestamp' => $timestamp, 'ONCF-Nonce' => $nonce, 'ONCF-Content-Hash' => $hash];
    $headers['ONCF-Signature'] = Oncf\Crypto::sign(Oncf\Crypto::request(Oncf\Config::VERSION, 'POST', $path, 'php.example', 'python.example', 'ed25519-1', $timestamp, $nonce, $hash, $id), $app->identity->secret);
    echo json_encode(['headers' => $headers, 'body' => base64_encode($raw)], JSON_THROW_ON_ERROR);
} else {
    $request = new Oncf\HttpRequest($packet->method, $packet->path, get_object_vars($packet->headers), base64_decode($packet->body, true), '198.51.100.10');
    $response = $app->handle($request);
    echo json_encode(['status' => $response->status, 'headers' => $response->headers, 'body' => base64_encode($response->body)], JSON_THROW_ON_ERROR);
}
