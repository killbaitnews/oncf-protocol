<?php
declare(strict_types=1);

namespace Oncf;

final class Negotiations
{
    public function __construct(private Config $config, private Peers $peers, private Clock $clock) {}

    public static function open(object $request): bool
    {
        return in_array($request->state, ['pending', 'accepted'], true);
    }

    public function expire(object $request): void
    {
        if (self::open($request) && Validation::timestamp($request->expires_at, true)->getTimestamp() <= $this->clock->now()) {
            $this->terminal($request, 'expired');
        }
    }

    public function handle(object $state, string $sender, object $op): Outcome
    {
        $id = Validation::uuid($op, 'operation_id');
        if (Validation::text($op, 'requesting_domain') !== $sender || Validation::text($op, 'target_domain') !== $this->config->domain) {
            throw ProtocolError::invalid();
        }
        $key = $sender . '|' . $id;
        $fingerprint = Json::fingerprint($op);
        $records = Store::section($state, 'operations');
        $requests = Store::section($state, 'negotiations');
        if (isset($records->{$key})) {
            $record = $records->{$key};
            if ($record->fingerprint !== $fingerprint) {
                return Outcome::error(409, 'duplicate_operation_conflict', $id);
            }
            if (($record->kind ?? '') === 'request') {
                $this->expire($requests->{$key});
                return $this->response($requests->{$key}, $id);
            }
            return Outcome::from($record->result);
        }
        try {
            $type = Validation::text($op, 'operation');
            $extra = match ($type) {
                'federation.request' => ['contact_emails'],
                'federation.confirm' => ['request_operation_id', 'agreement_id'],
                'federation.cancel' => ['request_operation_id'],
                default => throw ProtocolError::invalid(),
            };
            Validation::fields($op, ['protocol_version', 'operation', 'operation_id', 'requesting_domain', 'target_domain', ...$extra]);
            if ($type === 'federation.request') {
                Validation::contacts($op->contact_emails ?? []);
                if (!$this->config->automaticFederation) {
                    return Outcome::error(503, 'federation_requests_disabled', $id);
                }
                if ($this->peers->authorized(Store::entry($state, 'peers', $sender))) {
                    throw new ProtocolError(409, 'federation_request_closed');
                }
                foreach ($requests as $existing) {
                    $this->expire($existing);
                    if ($existing->requesting_domain === $sender && self::open($existing)) {
                        throw new ProtocolError(409, 'federation_request_conflict');
                    }
                }
                if (isset(Store::section($state, 'outgoing_intents')->{$sender})) {
                    throw new ProtocolError(409, 'federation_request_conflict');
                }
                $request = Json::object(['requesting_domain' => $sender, 'request_id' => $id, 'state' => 'pending', 'expires_at' => $this->clock->timestamp($this->clock->now() + 2592000)]);
                $requests->{$key} = $request;
                $records->{$key} = Json::object(['kind' => 'request', 'fingerprint' => $fingerprint, 'processed_at' => $this->clock->timestamp()]);
                if (isset($op->contact_emails)) {
                    Store::section($state, 'negotiation_contacts')->{$key} = $op->contact_emails;
                }
                if ($this->config->testingAutoApprove) {
                    $agreement = Validation::newUuid();
                    $links = new \stdClass();
                    foreach (Config::LINKS as $field) {
                        $links->{$field} = $this->config->capabilities[$field];
                    }
                    $this->peers->rules($state, $sender, Json::object(['agreement_id' => $agreement, 'links' => $links, 'source_ips' => [], 'ip_scope' => []]));
                    $this->decide($state, $sender, $id, true, $agreement);
                }
                return $this->response($request, $id);
            }
            $reference = Validation::uuid($op, 'request_operation_id');
            $agreement = $type === 'federation.confirm' ? Validation::uuid($op, 'agreement_id') : null;
            $request = $requests->{$sender . '|' . $reference} ?? null;
            if ($request === null) {
                foreach ($requests as $other) {
                    if ($other->request_id === $reference) {
                        throw new ProtocolError(403, 'unauthorized');
                    }
                }
                throw new ProtocolError(404, 'not_found');
            }
            $this->expire($request);
            if (!self::open($request)) {
                throw new ProtocolError(409, 'federation_request_closed');
            }
            if ($type === 'federation.confirm') {
                if ($request->state !== 'accepted') {
                    throw new ProtocolError(409, 'federation_not_accepted');
                }
                if ($request->agreement_id !== $agreement) {
                    throw new ProtocolError(409, 'agreement_mismatch');
                }
                $rules = Store::section($state, 'rules')->{$sender} ?? null;
                if ($rules === null || !$rules->valid || $rules->agreement_id !== $agreement) {
                    $this->terminal($request, 'rejected');
                    throw new ProtocolError(409, 'federation_request_closed');
                }
                $this->peers->activate($state, $sender, $reference, $agreement, true);
                $this->terminal($request, 'confirmed');
            } else {
                $this->terminal($request, 'cancelled');
            }
            $out = $this->response($request, $id, $reference, true);
        } catch (ProtocolError $e) {
            $out = Outcome::error($e->http, $e->protocolCode, $id);
            if (isset($op->request_operation_id) && is_string($op->request_operation_id) && Validation::isUuid($op->request_operation_id)) {
                $out->body->request_operation_id = $op->request_operation_id;
            }
        }
        if ($out->terminal()) {
            $records->{$key} = Json::object(['fingerprint' => $fingerprint, 'final' => true, 'processed_at' => $this->clock->timestamp(), 'result' => $out->record()]);
        }
        return $out;
    }

    public function decide(object $state, string $sender, string $id, bool $approve, ?string $agreement): void
    {
        $request = Store::section($state, 'negotiations')->{$sender . '|' . $id} ?? throw new ProtocolError(404, 'not_found');
        $this->expire($request);
        if (!self::open($request)) {
            throw new ProtocolError(409, 'federation_request_closed');
        }
        if (!$approve) {
            $this->terminal($request, 'rejected');
            return;
        }
        $rules = Store::section($state, 'rules')->{$sender} ?? null;
        if ($rules === null || !$rules->valid || $rules->agreement_id !== $agreement || (isset($request->agreement_id) && $request->agreement_id !== $agreement)) {
            throw new ProtocolError(409, 'agreement_mismatch');
        }
        if ($request->state === 'accepted') {
            return;
        }
        if ($this->peers->authorized(Store::entry($state, 'peers', $sender))) {
            throw new ProtocolError(409, 'federation_request_closed');
        }
        $request->state = 'accepted';
        $request->agreement_id = $agreement;
        $request->approved_at = $this->clock->timestamp();
    }

    private function terminal(object $request, string $state): void
    {
        $request->state = $state;
        $request->decided_at = $this->clock->timestamp();
    }

    private function response(object $request, string $id, ?string $reference = null, bool $command = false): Outcome
    {
        $pending = self::open($request);
        $out = Outcome::make($pending ? 202 : 200, $pending ? 'pending' : (($request->state === 'confirmed' || $command) ? 'processed' : 'rejected'), 'federation_' . $request->state, $id);
        foreach (['requesting_domain', 'expires_at', 'agreement_id', 'approved_at', 'decided_at'] as $field) {
            if (isset($request->{$field})) {
                $out->body->{$field} = $request->{$field};
            }
        }
        $out->body->responding_domain = $this->config->domain;
        $out->body->request_state = $request->state;
        if ($reference !== null) {
            $out->body->request_operation_id = $reference;
        }
        if ($pending) {
            $out->body->retry_after = 60;
        }
        if ($request->state === 'confirmed') {
            $out->body->relationship_id = $request->request_id;
        }
        return $out;
    }
}
