<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

final class Gateway
{
    public function __construct(private Config $config, private Store $store, private Identity $identity, private Clock $clock, private Discovery $discovery, private Peers $peers, private Operations $operations, private Negotiations $negotiations) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        if ($request->method === 'GET' && $request->target === '/.well-known/oncf.json') {
            return new HttpResponse(200, ['Content-Type' => 'application/json'], Json::encode($this->discovery->local()));
        }
        $sender = 'unknown';
        $id = null;
        try {
            if ($request->method !== 'POST' || str_contains($request->target, '?') || str_contains($request->target, '#') || str_contains($request->target, '%')) {
                throw ProtocolError::invalid();
            }
            try {
                $contentType = $request->header('Content-Type');
            } catch (ProtocolError $e) {
                throw ProtocolError::invalid();
            }
            if (!preg_match('~\Aapplication/json(?:\s*;\s*charset=utf-8)?\z~i', $contentType) || isset($request->headers['content-encoding'])) {
                throw ProtocolError::invalid();
            }
            if (strlen($request->body) > 1048576) {
                throw new ProtocolError(413, 'payload_too_large');
            }
            $body = Validation::object(Json::parse($request->body));
            if (Validation::text($body, 'protocol_version') !== Config::VERSION) {
                throw new ProtocolError(400, 'unsupported_version');
            }
            $sender = $this->authenticate($request, $body);
            $id = is_string($body->operation_id ?? null) ? $body->operation_id : null;
            $out = $this->store->transaction(fn(object $state): Outcome => $this->dispatch($state, $sender, $request, $body));
        } catch (ProtocolError $e) {
            $out = Outcome::error($e->http, $e->protocolCode, $id);
        } catch (\Throwable $e) {
            error_log('ONCF request processing failed: ' . get_class($e));
            $out = Outcome::error(500, 'internal_error', $id);
        }
        return $this->signed($request, $sender, $out);
    }

    private function authenticate(HttpRequest $request, object $body): string
    {
        $domain = $request->header('ONCF-Domain');
        $key = $request->header('ONCF-Key-Id');
        $id = $request->header('ONCF-Request-Id');
        $timestamp = $request->header('ONCF-Timestamp');
        $nonce = $request->header('ONCF-Nonce');
        $hash = $request->header('ONCF-Content-Hash');
        $signature = $request->header('ONCF-Signature');
        try {
            Validation::domain($domain);
        } catch (ProtocolError $e) {
            throw new ProtocolError(401, 'invalid_signature');
        }
        if (!Validation::isUuid($id) || strlen(Crypto::decode($nonce)) < 16 || $hash !== hash('sha256', $request->body)) {
            throw new ProtocolError(401, 'invalid_signature');
        }
        Crypto::fresh($timestamp, $this->clock);
        if (!Crypto::verify(Crypto::request($body->protocol_version, $request->method, $request->path(), $domain, $this->config->domain, $key, $timestamp, $nonce, $hash, $id), $signature, $this->discovery->key($domain, $key))) {
            throw new ProtocolError(401, 'invalid_signature');
        }
        $replay = $this->store->transaction(function (object $state) use ($domain, $nonce): bool {
            $nonces = Store::section($state, 'nonces');
            foreach ($nonces as $key => $expires) {
                if ($expires <= $this->clock->now()) {
                    unset($nonces->{$key});
                }
            }
            $key = $domain . '|' . $nonce;
            if (isset($nonces->{$key})) {
                return true;
            }
            $nonces->{$key} = $this->clock->now() + 600;
            return false;
        });
        if ($replay) {
            throw new ProtocolError(401, 'replay_detected');
        }
        return $domain;
    }

    public function dispatch(object $state, string $sender, HttpRequest $request, object $body): Outcome
    {
        $endpoint = basename($request->path());
        $peer = Store::entry($state, 'peers', $sender);
        $this->peers->source($peer, $endpoint, $request->source);
        $rate = Store::entry($state, 'rates', $sender);
        $bucket = intdiv($this->clock->now(), 60);
        if (($rate->bucket ?? null) !== $bucket) {
            $rate->bucket = $bucket;
            $rate->count = 0;
        }
        if ($rate->count >= $this->config->requestsPerMinute) {
            $out = Outcome::error(429, 'rate_limited', is_string($body->operation_id ?? null) ? $body->operation_id : null);
            $out->body->retry_after = 60 - $this->clock->now() % 60;
            return $out;
        }
        $rate->count++;
        if ($request->path() !== '/oncf/v1/' . $endpoint) {
            throw new ProtocolError(404, 'not_found');
        }
        if ($endpoint === 'health') {
            Validation::fields($body, ['protocol_version', 'requesting_domain']);
            if (Validation::text($body, 'requesting_domain') !== $sender) {
                throw ProtocolError::invalid();
            }
            return new Outcome(200, $this->peers->health($state, $sender));
        }
        if ($endpoint === 'federation-requests') {
            return $this->negotiations->handle($state, $sender, $body);
        }
        if (!$this->peers->authorized($peer)) {
            throw new ProtocolError(403, 'unauthorized');
        }
        return match ($endpoint) {
            'control' => $this->operations->control($state, $sender, $body),
            'batch' => $this->batch($state, $sender, $body),
            'comments', 'updates', 'deletions', 'skips' => $this->individual($state, $sender, $endpoint, $body),
            default => throw new ProtocolError(404, 'not_found'),
        };
    }

    private function individual(object $state, string $sender, string $endpoint, object $body): Outcome
    {
        $expected = ['comments' => 'create', 'updates' => 'update', 'deletions' => 'delete', 'skips' => 'skip'][$endpoint];
        if (($body->operation ?? null) !== $expected) {
            throw ProtocolError::invalid();
        }
        return $this->operations->process($state, $sender, $body);
    }

    private function batch(object $state, string $sender, object $body): Outcome
    {
        Validation::fields($body, ['protocol_version', 'operations']);
        $items = $body->operations ?? null;
        if (!is_array($items) || $items === []) {
            throw ProtocolError::invalid();
        }
        if (count($items) > 100) {
            throw new ProtocolError(413, 'payload_too_large');
        }
        $ids = [];
        foreach ($items as $item) {
            Validation::object($item);
            if (in_array($item->operation ?? '', ['federation.pause', 'federation.resume', 'federation.request', 'federation.confirm', 'federation.cancel'], true)) {
                throw ProtocolError::invalid();
            }
            $id = is_string($item->operation_id ?? null) ? $item->operation_id : null;
            if (Validation::isUuid($id)) {
                if (in_array($id, $ids, true)) {
                    throw ProtocolError::invalid();
                }
                $ids[] = $id;
            }
        }
        $outcomes = [];
        foreach ($items as $item) {
            $id = is_string($item->operation_id ?? null) ? $item->operation_id : null;
            $outcomes[] = ($item->protocol_version ?? null) === Config::VERSION ? $this->operations->process($state, $sender, $item) : Outcome::error(400, 'invalid_request', $id);
        }
        $out = Outcome::make(200, 'processed', 'batch_processed');
        $out->body->results = [];
        foreach ($outcomes as $index => $result) {
            $record = Store::section($state, 'operations')->{$sender . '|' . ($result->body->operation_id ?? '')} ?? null;
            if ($result->http === 202 && isset($record->result)) {
                $result = Outcome::from($record->result);
            }
            $row = Json::copy($result->body);
            unset($row->protocol_version);
            $row->index = $index;
            $row->http_status = $result->http;
            $out->body->results[] = $row;
        }
        return $out;
    }

    public function signed(HttpRequest $request, string $sender, Outcome $out): HttpResponse
    {
        $id = 'invalid';
        try {
            $candidate = $request->header('ONCF-Request-Id');
            if (Validation::isUuid($candidate)) {
                $id = $candidate;
            }
        } catch (ProtocolError $e) {
        }
        $body = Json::encode($out->body);
        $hash = hash('sha256', $body);
        $timestamp = $this->clock->timestamp();
        $headers = [
            'Content-Type' => 'application/json', 'Cache-Control' => 'no-store',
            'ONCF-Domain' => $this->config->domain, 'ONCF-Key-Id' => $this->config->keyId,
            'ONCF-Timestamp' => $timestamp, 'ONCF-Request-Id' => $id, 'ONCF-Content-Hash' => $hash,
            'ONCF-Signature' => Crypto::sign(Crypto::response(Config::VERSION, $out->http, $request->method, $request->path(), $this->config->domain, $sender, $this->config->keyId, $timestamp, $id, $hash), $this->identity->secret),
        ];
        if (in_array($out->http, [202, 429], true)) {
            $headers['Retry-After'] = (string) $out->body->retry_after;
        }
        return new HttpResponse($out->http, $headers, $body);
    }
}
