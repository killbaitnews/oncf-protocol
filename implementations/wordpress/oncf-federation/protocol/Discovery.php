<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

final class Discovery
{
    public function store(): Store { return $this->store; }
    public function __construct(private Config $config, private Store $store, private Identity $identity, private Clock $clock, private Transport $http) {}

    public function local(): object
    {
        $endpoints = new \stdClass();
        foreach (['federation' => 'comments', 'health' => 'health', 'updates' => 'updates', 'deletions' => 'deletions', 'skips' => 'skips', 'control' => 'control', 'batch' => 'batch', 'federation_requests' => 'federation-requests'] as $name => $path) {
            $endpoints->{$name} = 'https://' . $this->config->domain . '/oncf/v1/' . $path;
        }
        $document = Json::object([
            'protocol' => 'ONCF', 'protocol_versions' => [Config::VERSION], 'domain' => $this->config->domain,
            'updated_at' => $this->clock->timestamp(), 'endpoints' => $endpoints,
            'public_keys' => [Json::object(['key_id' => $this->config->keyId, 'algorithm' => 'Ed25519', 'public_key' => $this->identity->public, 'status' => 'active', 'created_at' => $this->identity->createdAt]), ...$this->config->additionalKeys],
            'capabilities' => Json::object($this->config->capabilities), 'contact_emails' => $this->config->contacts,
            'supports_automatic_federation' => $this->config->automaticFederation,
        ]);
        self::validate($document, $this->config->domain);
        return $document;
    }

    public function remote(string $domain, bool $refresh = false): object
    {
        Validation::domain($domain);
        $cached = $this->store->transaction(static fn(object $state): mixed => Json::copy(Store::section($state, 'discovery_cache')->{$domain} ?? null));
        if (!$refresh && $cached !== null && $cached->fetched_at + 900 > $this->clock->now()) {
            return $cached->document;
        }
        $response = $this->http->exchange('GET', 'https://' . $domain . '/.well-known/oncf.json', ['Accept' => 'application/json'], null);
        if ($response->status !== 200 || !preg_match('~\Aapplication/json(?:\s*;|\z)~i', $response->header('Content-Type'))) {
            throw new ProtocolError(503, 'service_unavailable');
        }
        $document = Validation::object(Json::parse($response->body));
        self::validate($document, $domain);
        $this->store->transaction(function (object $state) use ($document, $domain): void {
            $known = Store::entry($state, 'known_keys', $domain);
            foreach ($document->public_keys as $key) {
                if (isset($known->{$key->key_id}) && $known->{$key->key_id} !== $key->public_key) {
                    throw new ProtocolError(401, 'invalid_signature');
                }
                $known->{$key->key_id} = $key->public_key;
                if ($key->status === 'revoked') {
                    Store::entry($state, 'revoked_keys', $domain)->{$key->key_id} = true;
                }
            }
            Store::section($state, 'discovery_cache')->{$domain} = Json::object(['fetched_at' => $this->clock->now(), 'document' => $document]);
        });
        return $document;
    }

    public function key(string $domain, string $id): string
    {
        $document = $this->remote($domain);
        $find = static function (object $doc) use ($id): ?object {
            foreach ($doc->public_keys as $key) {
                if ($key->key_id === $id) {
                    return $key;
                }
            }
            return null;
        };
        $key = $find($document) ?? $find($this->remote($domain, true));
        $revoked = $this->store->transaction(static fn(object $state): bool => Store::entry($state, 'revoked_keys', $domain)->{$id} ?? false);
        if ($key === null || $key->status === 'revoked' || $revoked) {
            throw new ProtocolError(401, 'invalid_signature');
        }
        return $key->public_key;
    }

    public static function endpoint(object $document, string $endpoint): string
    {
        $url = Validation::text(Validation::object($document->endpoints ?? null), $endpoint);
        Validation::https($url, true);
        return $url;
    }

    public static function validate(object $document, string $domain): void
    {
        if (($document->protocol ?? '') !== 'ONCF' || ($document->domain ?? '') !== $domain || !is_array($document->protocol_versions ?? null) || empty($document->protocol_versions) || !is_bool($document->supports_automatic_federation ?? null) || !is_array($document->public_keys ?? null) || empty($document->public_keys)) {
            throw ProtocolError::invalid();
        }
        foreach ($document->protocol_versions as $version) {
            if (!is_string($version)) {
                throw ProtocolError::invalid();
            }
        }
        Validation::timestamp(Validation::text($document, 'updated_at'));
        Validation::contacts($document->contact_emails ?? []);
        foreach ((new Config())->capabilities as $field => $_) {
            if (!is_bool($document->capabilities->{$field} ?? null)) {
                throw ProtocolError::invalid();
            }
        }
        if (!$document->capabilities->supports_new_comments || !$document->capabilities->supports_deletions) {
            throw ProtocolError::invalid();
        }
        $ids = [];
        foreach ($document->public_keys as $key) {
            Validation::object($key);
            $id = Validation::text($key, 'key_id');
            if ($id === '' || in_array($id, $ids, true) || ($key->algorithm ?? '') !== 'Ed25519' || !in_array($key->status ?? '', ['active', 'rotating', 'revoked'], true)) {
                throw ProtocolError::invalid();
            }
            $ids[] = $id;
            Crypto::decode(Validation::text($key, 'public_key'), 32);
            Validation::timestamp(Validation::text($key, 'created_at'));
        }
        foreach (['federation', 'health', 'updates', 'deletions', 'skips', 'control', 'batch'] as $endpoint) {
            self::endpoint($document, $endpoint);
        }
        if ($document->supports_automatic_federation) {
            self::endpoint($document, 'federation_requests');
        }
    }
}
