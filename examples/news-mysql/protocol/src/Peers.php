<?php
declare(strict_types=1);

namespace Oncf;

final class Peers
{
    public function __construct(private Config $config, private Clock $clock) {}

    public function authorized(object $peer): bool
    {
        return ($peer->authorized ?? false) && (!isset($peer->prepared_until) || Validation::timestamp($peer->prepared_until, true)->getTimestamp() > $this->clock->now());
    }

    public function accepting(object $peer): bool
    {
        if (!$this->authorized($peer) || !($peer->accepting ?? true)) {
            return false;
        }
        foreach (Config::LINKS as $field) {
            if (($peer->links->{$field} ?? false) && !$this->config->capabilities[$field]) {
                return false;
            }
        }
        return true;
    }

    public function health(object $state, string $domain): \stdClass
    {
        $peer = Store::entry($state, 'peers', $domain);
        $authorized = $this->authorized($peer);
        $caps = Json::object($this->config->capabilities);
        foreach (Config::LINKS as $field) {
            $caps->{$field} = $authorized && ($peer->links->{$field} ?? false) && $this->config->capabilities[$field];
        }
        $body = Outcome::make(200, 'processed', 'success')->body;
        foreach ([
            'responding_domain' => $this->config->domain, 'requesting_domain' => $domain,
            'authenticated' => true, 'authorized' => $authorized,
            'relationship_id' => $authorized ? $peer->relationship_id : null,
            'agreement_id' => $authorized ? $peer->agreement_id : null,
            'federation_status' => $authorized && ($peer->outgoing ?? false) && !isset($peer->prepared_until) ? 'active' : 'paused',
            'accepting_operations' => $this->accepting($peer),
            'supported_comment_languages' => $this->config->languages, 'capabilities' => $caps,
        ] as $key => $value) {
            $body->{$key} = $value;
        }
        return $body;
    }

    public function rules(object $state, string $domain, object $input): void
    {
        $agreement = Validation::uuid($input, 'agreement_id');
        $links = Validation::object($input->links ?? null);
        Validation::fields($links, Config::LINKS);
        foreach (Config::LINKS as $field) {
            if (!isset($links->{$field}) || !is_bool($links->{$field}) || ($links->{$field} && !$this->config->capabilities[$field])) {
                throw ProtocolError::invalid();
            }
        }
        $ips = $input->source_ips ?? [];
        $scopes = $input->ip_scope ?? [];
        if (!is_array($ips) || !is_array($scopes)) {
            throw ProtocolError::invalid();
        }
        foreach ($ips as $range) {
            Validation::cidr($range);
        }
        foreach ($scopes as $scope) {
            if (!in_array($scope, ['health', 'control', 'federation-requests'], true)) {
                throw ProtocolError::invalid();
            }
        }
        $rules = Json::object(['agreement_id' => $agreement, 'valid' => true, 'links' => Json::copy($links), 'source_ips' => $ips, 'ip_scope' => $scopes]);
        $old = Store::section($state, 'rules')->{$domain} ?? null;
        if ($old !== null && $old->agreement_id === $agreement && (!($old->valid ?? false) || Json::canonical($old) !== Json::canonical($rules))) {
            throw new ProtocolError(409, 'agreement_mismatch');
        }
        if ($old !== null && $old->agreement_id !== $agreement) {
            if ($this->authorized(Store::entry($state, 'peers', $domain))) {
                throw new ProtocolError(409, 'federation_request_closed');
            }
            foreach (Store::section($state, 'negotiations') as $record) {
                if ($record->requesting_domain === $domain && $record->state === 'accepted') {
                    $this->closeProvisional($record);
                }
            }
        }
        Store::section($state, 'rules')->{$domain} = $rules;
        $peer = Store::entry($state, 'peers', $domain);
        if (!$this->authorized($peer)) {
            $peer->source_ips = $ips;
            $peer->ip_scope = $scopes;
        }
    }

    public function activate(object $state, string $domain, string $relationship, string $agreement, bool $outgoing): void
    {
        $rules = Store::section($state, 'rules')->{$domain} ?? null;
        if ($rules === null || !$rules->valid || $rules->agreement_id !== $agreement) {
            throw new ProtocolError(409, 'agreement_mismatch');
        }
        $peer = Store::entry($state, 'peers', $domain);
        if (($this->authorized($peer) && ($peer->relationship_id ?? '') !== $relationship) || (($peer->revoked ?? false) && ($peer->relationship_id ?? '') === $relationship)) {
            throw new ProtocolError(409, 'federation_request_closed');
        }
        $peer->authorized = true;
        $peer->revoked = false;
        unset($peer->remote_revoked_at);
        $peer->relationship_id = $relationship;
        $peer->agreement_id = $agreement;
        $peer->outgoing = $outgoing;
        $peer->accepting = true;
        unset($peer->prepared_until);
        foreach (['links', 'source_ips', 'ip_scope'] as $field) {
            $peer->{$field} = Json::copy($rules->{$field});
        }
    }

    public function revoke(object $state, string $domain): void
    {
        $peer = Store::entry($state, 'peers', $domain);
        $peer->authorized = $peer->outgoing = false;
        $peer->revoked = true;
        unset($peer->prepared_until);
        Store::entry($state, 'rules', $domain)->valid = false;
        foreach (Store::section($state, 'outbox') as $item) {
            if ($item->domain === $domain && in_array($item->endpoint, ['control', 'federation_requests'], true) && in_array($item->state, ['queued', 'pending', 'recovery_required'], true)) {
                $item->state = 'withdrawn';
            }
        }
        foreach (Store::section($state, 'negotiations') as $record) {
            if ($record->requesting_domain === $domain && Negotiations::open($record)) {
                $this->closeProvisional($record);
            }
        }
        $intent = Store::section($state, 'outgoing_intents')->{$domain} ?? null;
        if ($intent !== null) {
            $intent->withdrawn = true;
            $item = Store::section($state, 'outbox')->{$domain . '|' . $intent->request_id} ?? null;
            if ($item !== null && $item->state !== 'complete') {
                $item->state = 'withdrawn';
            }
        }
    }

    private function closeProvisional(object $record): void
    {
        $record->state = Validation::timestamp($record->expires_at, true)->getTimestamp() <= $this->clock->now() ? 'expired' : 'rejected';
        $record->decided_at = $this->clock->timestamp();
    }

    public function source(object $peer, string $endpoint, string $source): void
    {
        $applies = in_array($endpoint, ['comments', 'updates', 'deletions', 'skips', 'batch'], true) || in_array($endpoint, $peer->ip_scope ?? [], true);
        if (!$applies || empty($peer->source_ips)) {
            return;
        }
        foreach ($peer->source_ips as $range) {
            if (self::inCidr($source, $range)) {
                return;
            }
        }
        throw new ProtocolError(403, 'source_ip_not_allowed');
    }

    public static function inCidr(string $address, string $range): bool
    {
        $parts = explode('/', $range);
        $ip = @inet_pton($address);
        $net = @inet_pton($parts[0]);
        if ($ip === false || $net === false) {
            return false;
        }
        $mapped = str_repeat("\0", 10) . "\xff\xff";
        if (strlen($ip) === 16 && str_starts_with($ip, $mapped)) {
            $ip = substr($ip, 12);
        }
        $bits = isset($parts[1]) ? (int) $parts[1] : strlen($net) * 8;
        if (strlen($ip) !== strlen($net) || $bits < 0 || $bits > strlen($net) * 8) {
            return false;
        }
        for ($i = 0; $i < $bits; $i++) {
            $mask = 1 << (7 - $i % 8);
            if ((ord($ip[intdiv($i, 8)]) & $mask) !== (ord($net[intdiv($i, 8)]) & $mask)) {
                return false;
            }
        }
        return true;
    }
}
