<?php
declare(strict_types=1);

// Test-only routing: retain protocol HTTPS identities and signatures over loopback HTTP.
if (getenv('ONCF_WP_TEST_ALLOW_INSTALL') !== '1') { throw new RuntimeException('Disposable installations only.'); }
add_filter('pre_wp_mail', static fn(): bool => true);
// Core update/cron calls are unrelated to the protocol transport and must stay offline.
add_filter('pre_http_request', static fn() => new WP_Error('test_offline', 'Core HTTP requests are disabled in this disposable test.'));
add_filter('oncf_transport', static function () {
    return new class implements \ONCF\WordPress\Protocol\Transport {
        public function exchange(string $method, string $url, array $headers, ?string $body): \ONCF\WordPress\Protocol\HttpResponse {
            $map = json_decode((string) getenv('ONCF_FEDERATION_ROUTES'), true, 512, JSON_THROW_ON_ERROR);
            $host = parse_url($url, PHP_URL_HOST);
            $target = $map[$host] ?? '';
            if (!preg_match('~\Ahttp://127\.0\.0\.1:[0-9]+\z~', $target) || parse_url($url, PHP_URL_SCHEME) !== 'https') { throw new RuntimeException('Unexpected test destination.'); }
            $responseHeaders = [];
            $curl = curl_init($target . parse_url($url, PHP_URL_PATH) . (($query = parse_url($url, PHP_URL_QUERY)) ? '?' . $query : ''));
            $lines = ['Host: ' . $host];
            foreach ($headers as $name => $values) { foreach ((array) $values as $value) { $lines[] = $name . ': ' . $value; } }
            curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $lines, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_PROXY => '',
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                    if (str_starts_with($line, 'HTTP/')) { $responseHeaders = []; }
                    elseif (str_contains($line, ':')) { [$key, $value] = explode(':', $line, 2); $responseHeaders[strtolower(trim($key))][] = trim($value); }
                    return strlen($line);
                }]);
            if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, $body); }
            $response = curl_exec($curl);
            if ($response === false) { throw new RuntimeException(curl_error($curl)); }
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
            // Count real wire requests without storing signatures, bodies, or keys.
            file_put_contents((string) getenv('ONCF_FEDERATION_TRACE'), json_encode([$method, $host, parse_url($url, PHP_URL_PATH), $status]) . "\n", FILE_APPEND | LOCK_EX);
            return new \ONCF\WordPress\Protocol\HttpResponse($status, $responseHeaders, $response);
        }
    };
});
