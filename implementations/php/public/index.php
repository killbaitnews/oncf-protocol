<?php
declare(strict_types=1);

use Oncf\Application;
use Oncf\Config;
use Oncf\HttpRequest;
use Oncf\Outcome;
use Oncf\ProtocolError;

require dirname(__DIR__) . '/bootstrap.php';

// The web root contains no state, configuration secrets, or executable maintenance tools.
$app = new Application(Config::environment());
$headers = function_exists('getallheaders') ? getallheaders() : [];
$body = file_get_contents('php://input', false, null, 0, 1048577);
$request = new HttpRequest($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/', $headers, $body === false ? '' : $body, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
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
