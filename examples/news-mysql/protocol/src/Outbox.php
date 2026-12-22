<?php
declare(strict_types=1);

namespace Oncf;

final class Outbox
{
    public function __construct(private Config $config, private Store $store, private Peers $peers, private Client $client, private Clock $clock, private Operations $operations) {}

    public function enqueue(object $state, string $domain, object $body, string $endpoint): string
    {
        $id = Validation::uuid($body, 'operation_id');
        $key = $domain . '|' . $id;
        $queue = Store::section($state, 'outbox');
        if (isset($queue->{$key})) {
            throw new ProtocolError(409, 'duplicate_operation_conflict');
        }
        $queue->{$key} = Json::object(['domain' => $domain, 'endpoint' => $endpoint, 'body' => Json::copy($body), 'state' => 'queued', 'created_at' => $this->clock->timestamp(), 'attempts' => 0, 'next_at' => 0]);
        return $id;
    }

    public function health(string $domain): object
    {
        $expected = $this->store->transaction(static fn(object $state): object => Json::copy(Store::section($state, 'peers')->{$domain} ?? new \stdClass()));
        $out = $this->client->send($domain, 'health', Json::object(['protocol_version' => Config::VERSION, 'requesting_domain' => $this->config->domain]));
        $body = $out->body;
        if ($out->http !== 200 || ($body->authenticated ?? false) !== true || ($body->requesting_domain ?? '') !== $this->config->domain || ($body->responding_domain ?? '') !== $domain || !is_bool($body->authorized ?? null) || !is_bool($body->accepting_operations ?? null) || !in_array($body->federation_status ?? '', ['active', 'paused'], true)) {
            throw new ProtocolError(503, 'service_unavailable');
        }
        foreach ($this->config->capabilities as $field => $_) {
            if (!is_bool($body->capabilities->{$field} ?? null)) {
                throw ProtocolError::invalid();
            }
        }
        if (!$body->capabilities->supports_new_comments || !$body->capabilities->supports_deletions || !is_array($body->supported_comment_languages ?? null)) {
            throw ProtocolError::invalid();
        }
        if ($body->authorized) {
            Validation::uuid($body, 'relationship_id');
            Validation::uuid($body, 'agreement_id');
        } elseif (!property_exists($body, 'relationship_id') || !property_exists($body, 'agreement_id') || $body->relationship_id !== null || $body->agreement_id !== null || $body->accepting_operations || $body->federation_status !== 'paused') {
            throw ProtocolError::invalid();
        }
        $this->rememberHealth($domain, $body, $expected);
        return $body;
    }

    public static function matches(object $peer, object $health): bool
    {
        return ($health->authorized ?? false) && ($peer->relationship_id ?? '') === ($health->relationship_id ?? '') && ($peer->agreement_id ?? '') === ($health->agreement_id ?? '');
    }

    public function tick(): void
    {
        $this->store->transaction(function (object $state): void {
            $this->operations->expire($state);
        });
        $keys = $this->store->transaction(function (object $state): array {
            $keys = [];
            foreach (Store::section($state, 'outbox') as $key => $item) {
                if (in_array($item->state, ['queued', 'pending'], true) && $item->next_at <= $this->clock->now()) {
                    $keys[] = $key;
                }
            }
            return $keys;
        });
        foreach ($keys as $key) {
            $this->attempt($key);
        }
        $domains = $this->store->transaction(function (object $state): array {
            $domains = [];
            foreach (Store::section($state, 'peers') as $domain => $peer) {
                if ($this->peers->authorized($peer) && ($peer->outgoing ?? false) && ($peer->last_health_at ?? 0) + 900 <= $this->clock->now()) {
                    $domains[] = $domain;
                }
            }
            return $domains;
        });
        foreach ($domains as $domain) {
            try {
                $this->health($domain);
            } catch (\Throwable $e) {
                $this->rememberHealth($domain, null);
            }
        }
    }

    private function rememberHealth(string $domain, ?object $health, ?object $expected = null): void
    {
        $this->store->transaction(function (object $state) use ($domain, $health, $expected): void {
            $peer = Store::entry($state, 'peers', $domain);
            // A response for the previous relationship cannot change newly negotiated consent.
            if ($expected !== null && (($peer->relationship_id ?? null) !== ($expected->relationship_id ?? null)
                || ($peer->agreement_id ?? null) !== ($expected->agreement_id ?? null)
                || ($peer->revoked ?? false) !== ($expected->revoked ?? false))) {
                return;
            }
            $peer->last_health_at = $this->clock->now();
            $peer->health_ok = $health !== null && self::matches($peer, $health);
            // Only verified, explicit withdrawal ends consent; outages and pauses do not.
            if ($health !== null && !$health->authorized && $this->peers->authorized($peer) && !isset($peer->prepared_until)) {
                $this->peers->revoke($state, $domain);
                $peer->remote_revoked_at = $this->clock->timestamp();
            }
        });
    }

    private function attempt(string $key): void
    {
        $item = $this->store->transaction(static fn(object $state): mixed => Json::copy(Store::section($state, 'outbox')->{$key} ?? null));
        if ($item === null || !isset($item->body)) {
            return;
        }
        $domain = $item->domain;
        $revoked = $this->store->transaction(static fn(object $state): bool => Store::section($state, 'peers')->{$domain}->revoked ?? false);
        if ($revoked && $item->endpoint !== 'federation_requests') {
            return;
        }
        $ordinary = !in_array($item->endpoint, ['control', 'federation_requests'], true);
        try {
            $health = null;
            if ($ordinary) {
                $health = $this->health($domain);
            }
            $item = $this->store->transaction(function (object $state) use ($key, $domain, $ordinary, $health): ?object {
                $current = Store::section($state, 'outbox')->{$key} ?? null;
                if ($current === null || !in_array($current->state, ['queued', 'pending'], true)) {
                    return null;
                }
                $body = $current->body;
                $peer = Store::entry($state, 'peers', $domain);
                if ($ordinary && $body->operation === 'skip') {
                    foreach (Store::section($state, 'outbox') as $other) {
                        if ($other->domain === $domain && ($other->body->comment_id ?? '') === $body->comment_id && ($other->body->operation ?? '') === 'delete' && isset($other->first_sent) && in_array($other->state, ['queued', 'pending', 'recovery_required'], true)) {
                            $current->last_error = 'delete_requires_recovery';
                            $current->next_at = $this->clock->now() + 60;
                            return null;
                        }
                    }
                }
                if ($ordinary) {
                    if (!$this->peers->authorized($peer) || !self::matches($peer, $health) || ($body->operation !== 'delete' && (!($peer->outgoing ?? false) || !$health->accepting_operations))) {
                        $current->last_error = 'federation_paused';
                        $current->next_at = $this->clock->now() + 60;
                        return null;
                    }
                    if (!isset($body->sequence) && !in_array($body->operation, ['delete', 'skip'], true)) {
                        foreach (Store::section($state, 'outbox') as $otherKey => $other) {
                            if ($otherKey !== $key && $other->domain === $domain && ($other->body->comment_id ?? '') === $body->comment_id && isset($other->first_sent) && in_array($other->state, ['queued', 'pending', 'recovery_required'], true)) {
                                $current->last_error = 'sequence_gap';
                                $current->next_at = $this->clock->now() + 60;
                                return null;
                            }
                        }
                    }
                    if ($body->operation === 'update' && !isset($body->sequence) && !$health->capabilities->{$body->update_type === 'votes' ? 'supports_vote_updates' : 'supports_edits'}) {
                        $current->last_error = 'unsupported_capability';
                        $current->next_at = $this->clock->now() + 900;
                        return null;
                    }
                } elseif ($current->endpoint === 'control' && !$this->peers->authorized($peer)) {
                    $current->next_at = $this->clock->now() + 60;
                    return null;
                }
                if ($current->endpoint !== 'federation_requests' && isset($current->first_sent) && $current->first_sent + 604800 <= $this->clock->now() && !($current->explicit_recovery ?? false)) {
                    $current->state = 'recovery_required';
                    return null;
                }
                if ($ordinary && !isset($body->sequence)) {
                    $stream = $domain . '|' . $body->comment_id;
                    $sequences = Store::section($state, 'outbound_sequences');
                    $next = ($sequences->{$stream} ?? 0) + 1;
                    if (($body->operation === 'create' && $next !== 1) || (in_array($body->operation, ['update', 'skip'], true) && $next === 1)) {
                        throw new ProtocolError(409, 'recovery_requires_create');
                    }
                    $body->sequence = $next;
                    $sequences->{$stream} = $next;
                }
                if ($ordinary) {
                    $current->comment_id = $body->comment_id;
                    $current->sequence = $body->sequence;
                }
                $current->first_sent ??= $this->clock->now();
                $current->attempts++;
                return Json::copy($current);
            });
            if ($item === null) {
                return;
            }
            $response = $this->client->send($domain, $item->endpoint, $item->body);
            $confirmationHealth = null;
            if ($item->endpoint === 'federation_requests' && $response->http === 200 && $response->body->code === 'federation_confirmed') {
                $confirmationHealth = $this->health($domain);
            }
            $this->store->transaction(function (object $state) use ($key, $domain, $item, $response, $ordinary, $confirmationHealth): void {
                $current = Store::section($state, 'outbox')->{$key};
                if (!in_array($current->state, ['queued', 'pending'], true)) {
                    return;
                }
                if ($response->http === 202) {
                    $current->state = 'pending';
                    $current->next_at = $this->clock->now() + Validation::positive($response->body, 'retry_after');
                } elseif ($response->http >= 500 || in_array($response->http, [401, 403, 429], true)) {
                    $current->state = 'pending';
                    $current->next_at = $this->clock->now() + ($response->http === 429 ? Validation::positive($response->body, 'retry_after') : $this->backoff($current));
                } else {
                    $current->state = $response->http < 300 ? 'complete' : 'failed';
                    unset($current->body);
                }
                $current->result = $response->record();
                if ($item->endpoint === 'federation_requests') {
                    $this->administrativeResult($state, $domain, $item->body, $response, $confirmationHealth);
                }
                if ($ordinary && $response->http === 200 && in_array($response->body->code, ['success', 'comment_deleted'], true) && in_array($item->body->operation, ['delete', 'skip'], true)) {
                    $this->finalizeCovered($state, $domain, $item->body);
                }
            });
        } catch (\Throwable $e) {
            $this->store->transaction(function (object $state) use ($key, $e, $item): void {
                $current = Store::section($state, 'outbox')->{$key} ?? null;
                if ($current !== null && in_array($current->state, ['queued', 'pending'], true)) {
                    $current->last_error = $e instanceof ProtocolError ? $e->protocolCode : 'service_unavailable';
                    $current->next_at = $this->clock->now() + ($item === null ? 60 : $this->backoff($item));
                }
            });
        }
    }

    private function administrativeResult(object $state, string $domain, object $request, Outcome $response, ?object $health): void
    {
        $intents = Store::section($state, 'outgoing_intents');
        $intent = $intents->{$domain} ?? null;
        $reference = $request->operation === 'federation.request' ? $request->operation_id : $request->request_operation_id;
        if ($intent === null || $intent->request_id !== $reference) {
            return;
        }
        $body = $response->body;
        if ($response->http === 202) {
            foreach (['request_state', 'agreement_id', 'approved_at', 'expires_at'] as $field) {
                if (isset($body->{$field})) {
                    $intent->{$field} = $body->{$field};
                }
            }
        } elseif ($response->http === 200) {
            $intent->request_state = $body->request_state;
            $peer = Store::entry($state, 'peers', $domain);
            if ($body->request_state === 'confirmed') {
                $rules = Store::entry($state, 'rules', $domain);
                if (($peer->authorized ?? false) && !($intent->withdrawn ?? false) && ($peer->relationship_id ?? '') === $reference && ($peer->agreement_id ?? '') === ($body->agreement_id ?? '') && ($rules->valid ?? false) && ($rules->agreement_id ?? '') === ($peer->agreement_id ?? '') && $health !== null && self::matches($peer, $health)) {
                    unset($peer->prepared_until);
                    $peer->confirmation_verified = true;
                }
            } elseif (in_array($body->request_state, ['rejected', 'expired', 'cancelled'], true)) {
                if (($peer->relationship_id ?? '') === $reference && isset($peer->prepared_until)) {
                    $peer->authorized = $peer->outgoing = false;
                }
                unset($intents->{$domain});
            }
        }
    }

    private function finalizeCovered(object $state, string $domain, object $sent): void
    {
        foreach (Store::section($state, 'outbox') as $item) {
            if ($item->domain === $domain && ($item->body->comment_id ?? '') === $sent->comment_id && ($sent->operation === 'delete' || (isset($item->body->sequence) && $item->body->sequence < $sent->sequence))) {
                unset($item->body);
                $item->state = 'superseded';
            }
        }
    }

    private function backoff(object $item): int
    {
        return min(3600, 60 << min(6, $item->attempts));
    }
}
