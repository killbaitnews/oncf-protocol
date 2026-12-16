<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

class Client
{
    public function __construct(private Config $config, private Identity $identity, private Discovery $discovery, private Clock $clock, private Transport $http) {}

    public function send(string $domain, string $endpoint, object $body): Outcome
    {
        $resume = $this->discovery->store()->transaction(static fn(object $state): int => (int) (Store::section($state, 'peer_cooldowns')->{$domain} ?? 0));
        if ($resume > $this->clock->now()) { throw new ProtocolError(429, 'rate_limited', $resume - $this->clock->now()); }
        $document = $this->discovery->remote($domain);
        if (!in_array(Config::VERSION, $document->protocol_versions, true)) {
            throw new ProtocolError(400, 'unsupported_version');
        }
        $url = Discovery::endpoint($document, $endpoint);
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        $raw = Json::encode($body);
        $id = Validation::newUuid();
        $nonce = Crypto::encode(random_bytes(24));
        $timestamp = $this->clock->timestamp();
        $hash = hash('sha256', $raw);
        $headers = [
            'Content-Type' => 'application/json', 'Accept' => 'application/json',
            'ONCF-Domain' => $this->config->domain, 'ONCF-Key-Id' => $this->config->keyId,
            'ONCF-Request-Id' => $id, 'ONCF-Timestamp' => $timestamp, 'ONCF-Nonce' => $nonce,
            'ONCF-Content-Hash' => $hash,
            'ONCF-Signature' => Crypto::sign(Crypto::request(Config::VERSION, 'POST', $path, $this->config->domain, $domain, $this->config->keyId, $timestamp, $nonce, $hash, $id), $this->identity->secret),
        ];
        $result = $this->verify($this->http->exchange('POST', $url, $headers, $raw), $domain, $path, $id, $body);
        if ($result->http === 429) {
            $this->discovery->store()->transaction(function (object $state) use ($domain, $result): void {
                $map = Store::section($state, 'peer_cooldowns');
                $map->{$domain} = max($map->{$domain} ?? 0, min(9007199254740991, $this->clock->now() + Validation::positive($result->body, 'retry_after')));
            });
        }
        return $result;
    }

    public function verify(HttpResponse $response, string $domain, string $path, string $requestId, object $request): Outcome
    {
        $key = $response->header('ONCF-Key-Id');
        $timestamp = $response->header('ONCF-Timestamp');
        $hash = $response->header('ONCF-Content-Hash');
        if ($response->header('ONCF-Domain') !== $domain || $response->header('ONCF-Request-Id') !== $requestId || $hash !== hash('sha256', $response->body)) {
            throw new ProtocolError(401, 'invalid_signature');
        }
        Crypto::fresh($timestamp, $this->clock);
        $body = Validation::object(Json::parse($response->body));
        if (($body->protocol_version ?? '') !== Config::VERSION) {
            throw new ProtocolError(400, 'unsupported_version');
        }
        if (!Crypto::verify(Crypto::response(Config::VERSION, $response->status, 'POST', $path, $domain, $this->config->domain, $key, $timestamp, $requestId, $hash), $response->header('ONCF-Signature'), $this->discovery->key($domain, $key))) {
            throw new ProtocolError(401, 'invalid_signature');
        }
        $headers = new HttpRequest('POST', '/', $response->headers, '');
        if (!preg_match('~\Aapplication/json(?:\s*;\s*charset=utf-8)?\z~i', $response->header('Content-Type')) || isset($headers->headers['content-encoding'])) {
            throw ProtocolError::invalid();
        }
        if (isset($request->operation_id) && ($body->operation_id ?? '') !== $request->operation_id) {
            throw ProtocolError::invalid();
        }
        self::validateOutcome($response->status, $body, $request->operation ?? '');
        if (in_array($response->status, [202, 429], true)) {
            $retry = Validation::positive($body, 'retry_after');
            if (($response->status === 202 && $retry < 60) || $response->header('Retry-After') !== (string) $retry) {
                throw ProtocolError::invalid();
            }
        }
        if (str_starts_with($request->operation ?? '', 'federation.') && isset($body->request_state)) {
            if (($body->requesting_domain ?? '') !== $this->config->domain || ($body->responding_domain ?? '') !== $domain) {
                throw ProtocolError::invalid();
            }
            Validation::timestamp(Validation::text($body, 'expires_at'), true);
            if (in_array($body->request_state, ['accepted', 'confirmed'], true)) {
                Validation::uuid($body, 'agreement_id');
                Validation::timestamp(Validation::text($body, 'approved_at'), true);
            }
            if (in_array($body->request_state, ['confirmed', 'rejected', 'expired', 'cancelled'], true)) {
                Validation::timestamp(Validation::text($body, 'decided_at'), true);
            }
            if (isset($request->request_operation_id) && ($body->request_operation_id ?? '') !== $request->request_operation_id) {
                throw ProtocolError::invalid();
            }
            if ($body->request_state === 'confirmed' && ($body->relationship_id ?? '') !== ($request->request_operation_id ?? $request->operation_id)) {
                throw ProtocolError::invalid();
            }
            if (isset($request->agreement_id) && isset($body->agreement_id) && $request->agreement_id !== $body->agreement_id) {
                throw ProtocolError::invalid();
            }
        }
        return new Outcome($response->status, $body);
    }

    public static function validateOutcome(int $http, object $body, string $operation): void
    {
        $code = Validation::text($body, 'code');
        $expected = match ($code) {
            'success', 'stale_operation', 'comment_deleted', 'reply_target_unknown', 'sequence_skipped', 'batch_processed', 'federation_confirmed', 'federation_rejected', 'federation_expired', 'federation_cancelled' => 200,
            'sequence_gap', 'federation_pending', 'federation_accepted' => 202,
            'invalid_request', 'unsupported_version', 'unsupported_capability' => 400,
            'invalid_signature', 'replay_detected' => 401, 'unauthorized', 'source_ip_not_allowed' => 403,
            'not_found' => 404, 'duplicate_operation_conflict', 'sequence_conflict', 'recovery_requires_create', 'federation_not_accepted', 'agreement_mismatch', 'federation_request_closed', 'federation_request_conflict' => 409,
            'payload_too_large' => 413, 'rate_limited' => 429, 'internal_error' => 500,
            'federation_paused', 'service_unavailable', 'pending_expired', 'federation_requests_disabled' => 503,
            default => throw ProtocolError::invalid(),
        };
        $status = match ($code) {
            'success' => in_array($operation, ['create', 'update'], true) ? 'accepted' : 'processed',
            'stale_operation', 'comment_deleted', 'reply_target_unknown', 'sequence_skipped' => 'ignored',
            'sequence_gap', 'pending_expired', 'federation_pending', 'federation_accepted' => 'pending',
            'batch_processed', 'federation_confirmed' => 'processed',
            'federation_cancelled' => $operation === 'federation.cancel' ? 'processed' : 'rejected',
            default => 'rejected',
        };
        if ($http !== $expected || ($body->status ?? '') !== $status) {
            throw ProtocolError::invalid();
        }
    }
}
