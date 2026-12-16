<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

/** Pin validated DNS addresses with CURLOPT_RESOLVE, retaining TLS hostname verification. */
final class PublicHttp implements Transport
{
    public static function publicAddress(string $address): bool
    {
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        foreach (['0.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8'] as $range) {
            if (Peers::inCidr($address, $range)) {
                return false;
            }
        }
        return !str_contains($address, ':') || Peers::inCidr($address, '2000::/3');
    }

    public function exchange(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        $parts = Validation::https($url, true);
        $host = strtolower(idn_to_ascii($parts['host'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $parts['host']);
        $port = $parts['port'] ?? 443;
        $literal = trim($host, '[]');
        $addresses = [];
        if (filter_var($literal, FILTER_VALIDATE_IP)) {
            $addresses[] = $literal;
        } else {
            foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                if (isset($record['ip']) || isset($record['ipv6'])) {
                    $addresses[] = $record['ip'] ?? $record['ipv6'];
                }
            }
        }
        if ($addresses === []) {
            throw new ProtocolError(503, 'service_unavailable');
        }
        foreach ($addresses as $address) {
            if (!self::publicAddress($address)) {
                throw new ProtocolError(503, 'service_unavailable');
            }
        }
        $pinned = array_map(static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, array_unique($addresses));
        $url = 'https://' . (str_contains($host, ':') ? '[' . $literal . ']' : $host) . (isset($parts['port']) ? ':' . $port : '') . ($parts['path'] ?? '/');
        $responseHeaders = [];
        $responseBody = '';
        $headerBytes = 0;
        $handle = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0, CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '', CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true,
            CURLOPT_HTTPHEADER => array_map(static fn(string $key, string $value): string => $key . ': ' . $value, array_keys($headers), array_values($headers)),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders, &$headerBytes): int {
                $headerBytes += strlen($line);
                if ($headerBytes > 65536) {
                    return 0;
                }
                if (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$key, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower($key)][] = trim($value);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$responseBody): int {
                if (strlen($responseBody) + strlen($chunk) > 1048576) {
                    return 0;
                }
                $responseBody .= $chunk;
                return strlen($chunk);
            },
        ];
        if (!filter_var($literal, FILTER_VALIDATE_IP)) {
            $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . implode(',', $pinned)];
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);
        $ok = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($ok === false || $status < 100 || ($status >= 300 && $status < 400)) {
            throw new ProtocolError(503, 'service_unavailable');
        }
        return new HttpResponse($status, $responseHeaders, $responseBody);
    }
}
