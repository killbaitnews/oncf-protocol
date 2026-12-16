<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

/** Local integration API; remote federation messages cannot change these policies. */
final class Admin
{
    public function __construct(private Config $config, private Store $store, private Peers $peers, private Negotiations $negotiations, private Outbox $outbox, private Discovery $discovery, private Clock $clock) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        try {
            if ($this->config->adminToken === '') {
                throw new ProtocolError(404, 'not_found');
            }
            try {
                $token = $request->header('Authorization');
            } catch (ProtocolError $e) {
                throw new ProtocolError(403, 'unauthorized');
            }
            if (!hash_equals('Bearer ' . $this->config->adminToken, $token)) {
                throw new ProtocolError(403, 'unauthorized');
            }
            if (str_contains($request->target, '?') || str_contains($request->target, '%') || strlen($request->body) > 1048576) {
                throw ProtocolError::invalid();
            }
            $segments = explode('/', trim($request->path(), '/'));
            $route = array_slice($segments, 2);
            if ($request->method === 'GET' && count($route) === 1 && in_array($route[0], ['peers', 'rules', 'negotiations', 'outgoing_intents', 'outbox', 'operations', 'comments'], true)) {
                $body = $this->store->transaction(static fn(object $state): mixed => Json::copy(Store::section($state, $route[0])));
            } elseif ($request->method === 'POST') {
                $input = Validation::object(Json::parse($request->body === '' ? '{}' : $request->body));
                $body = $this->post($route, $input);
            } else {
                throw new ProtocolError(404, 'not_found');
            }
            return new HttpResponse(200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], Json::encode($body));
        } catch (ProtocolError $e) {
            return new HttpResponse($e->http, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], Json::encode(Outcome::error($e->http, $e->protocolCode)->body));
        } catch (\Throwable $e) {
            error_log('ONCF administration failed: ' . get_class($e));
            return new HttpResponse(500, ['Content-Type' => 'application/json'], Json::encode(Outcome::error(500, 'internal_error')->body));
        }
    }

    private function post(array $route, object $input): object
    {
        if ($route === ['blocks']) {
            $domain = Validation::domain(Validation::text($input, 'domain'));
            $author = Validation::text($input, 'author_id');
            if (!is_bool($input->blocked ?? null)) {
                throw ProtocolError::invalid();
            }
            return $this->store->transaction(static function (object $state) use ($domain, $author, $input): object {
                Store::section($state, 'blocks')->{$domain . '|' . $author} = $input->blocked;
                return Json::object(['saved' => true]);
            });
        }
        $domain = Validation::domain($route[1] ?? '');
        if (count($route) === 3 && $route[0] === 'peers') {
            $action = $route[2];
            $health = $action === 'enable-outgoing' ? $this->outbox->health($domain) : null;
            return $this->store->transaction(function (object $state) use ($domain, $action, $health, $input): object {
                $peer = Store::entry($state, 'peers', $domain);
                switch ($action) {
                    case 'rules':
                        $this->peers->rules($state, $domain, $input);
                        break;
                    case 'activate':
                        if (isset(Store::section($state, 'outgoing_intents')->{$domain})) {
                            throw new ProtocolError(409, 'federation_request_conflict');
                        }
                        foreach (Store::section($state, 'negotiations') as $record) {
                            $this->negotiations->expire($record);
                            if ($record->requesting_domain === $domain && Negotiations::open($record)) {
                                $this->negotiations->decide($state, $domain, $record->request_id, false, null);
                            }
                        }
                        $this->peers->activate($state, $domain, Validation::uuid($input, 'relationship_id'), Validation::uuid($input, 'agreement_id'), false);
                        break;
                    case 'revoke':
                        $this->peers->revoke($state, $domain);
                        break;
                    case 'pause':
                        $peer->outgoing = false;
                        $this->control($state, $domain, $peer, true);
                        break;
                    case 'enable-outgoing':
                        if (!$this->peers->authorized($peer) || isset($peer->prepared_until) || !Outbox::matches($peer, $health)) {
                            throw new ProtocolError(409, 'agreement_mismatch');
                        }
                        $peer->outgoing = true;
                        $this->control($state, $domain, $peer, false);
                        $intents = Store::section($state, 'outgoing_intents');
                        if (($intents->{$domain}->request_state ?? '') === 'confirmed') {
                            unset($intents->{$domain});
                        }
                        break;
                    case 'acceptance':
                        if (!is_bool($input->accepting ?? null)) {
                            throw ProtocolError::invalid();
                        }
                        $peer->accepting = $input->accepting;
                        break;
                    default:
                        throw new ProtocolError(404, 'not_found');
                }
                return $this->peers->health($state, $domain);
            });
        }
        if (count($route) === 4 && $route[0] === 'negotiations' && in_array($route[3], ['accept', 'reject'], true)) {
            $result = $this->store->transaction(function (object $state) use ($domain, $route, $input): object {
                try {
                    $this->negotiations->decide($state, $domain, $route[2], $route[3] === 'accept', $route[3] === 'accept' ? Validation::uuid($input, 'agreement_id') : null);
                    return Json::object(['saved' => true]);
                } catch (ProtocolError $e) {
                    // A deadline transition remains durable even when this approval is rejected.
                    return $e;
                }
            });
            if ($result instanceof ProtocolError) {
                throw $result;
            }
            return $result;
        }
        if (count($route) === 3 && $route[0] === 'requests') {
            return $this->request($domain, $route[2]);
        }
        if (count($route) === 2 && $route[0] === 'outbox') {
            $body = $this->outgoingBody($input);
            return $this->store->transaction(function (object $state) use ($domain, $body): object {
                if (!$this->peers->authorized(Store::entry($state, 'peers', $domain))) {
                    throw new ProtocolError(403, 'unauthorized');
                }
                return Json::object(['operation_id' => $this->outbox->enqueue($state, $domain, $body, self::endpoint($body->operation))]);
            });
        }
        if (count($route) === 4 && $route[0] === 'outbox') {
            return $this->store->transaction(function (object $state) use ($domain, $route, $input): object {
                $item = Store::section($state, 'outbox')->{$domain . '|' . $route[2]} ?? throw new ProtocolError(404, 'not_found');
                if ($route[3] === 'recover') {
                    if (!isset($item->body) || !in_array($item->state, ['queued', 'pending', 'recovery_required'], true)) {
                        throw new ProtocolError(409, 'federation_request_closed');
                    }
                    $item->explicit_recovery = true;
                    $item->state = 'queued';
                    $item->next_at = max($item->next_at, $this->clock->now());
                    return Json::object(['saved' => true]);
                }
                if ($route[3] !== 'replace' || ($input->pre_admission_rejection ?? false) !== true || $item->state !== 'failed' || !isset($item->sequence) || !in_array($item->result->body->code ?? '', ['invalid_request', 'payload_too_large', 'unsupported_capability', 'recovery_requires_create'], true)) {
                    throw new ProtocolError(409, 'sequence_conflict');
                }
                $body = $this->outgoingBody(Validation::object($input->operation ?? null));
                if ($body->comment_id !== $item->comment_id) {
                    throw ProtocolError::invalid();
                }
                $body->sequence = $item->sequence;
                $body->operation_id = Validation::newUuid();
                $id = $this->outbox->enqueue($state, $domain, $body, self::endpoint($body->operation));
                $item->state = 'replaced';
                return Json::object(['operation_id' => $id]);
            });
        }
        throw new ProtocolError(404, 'not_found');
    }

    private function outgoingBody(object $input): object
    {
        Validation::fields($input, ['operation', 'operation_id', 'protocol_version', 'comment_id', 'comment', 'update_type']);
        $body = Json::copy($input);
        $body->protocol_version = Config::VERSION;
        $body->operation_id ??= Validation::newUuid();
        Validation::uuid($body, 'operation_id');
        $type = Validation::text($body, 'operation');
        self::endpoint($type);
        Validation::commentId(Validation::text($body, 'comment_id'), $this->config->domain);
        if (in_array($type, ['create', 'update'], true)) {
            $comment = Validation::object($body->comment ?? null);
            if (Validation::text($comment, 'id') !== $body->comment_id) {
                throw ProtocolError::invalid();
            }
            if ($type === 'update' && !in_array(Validation::text($body, 'update_type'), ['content', 'votes'], true)) {
                throw ProtocolError::invalid();
            }
            if ($type === 'create' && property_exists($body, 'update_type')) {
                throw ProtocolError::invalid();
            }
            Validation::comment($comment, $type === 'create', $body->update_type ?? '', $this->config->domain);
        } elseif (property_exists($body, 'comment') || property_exists($body, 'update_type')) {
            throw ProtocolError::invalid();
        }
        return $body;
    }

    private static function endpoint(string $type): string
    {
        return match ($type) {
            'create' => 'federation', 'update' => 'updates', 'delete' => 'deletions', 'skip' => 'skips',
            default => throw ProtocolError::invalid(),
        };
    }

    private function control(object $state, string $domain, object $peer, bool $pause): void
    {
        if (!$this->peers->authorized($peer)) {
            throw new ProtocolError(403, 'unauthorized');
        }
        $peer->outbound_control_sequence = ($peer->outbound_control_sequence ?? 0) + 1;
        $body = self::base($pause ? 'federation.pause' : 'federation.resume');
        $body->control_sequence = $peer->outbound_control_sequence;
        $body->reason = 'Administrator action';
        $body->timestamp = $this->clock->timestamp();
        $this->outbox->enqueue($state, $domain, $body, 'control');
    }

    private function request(string $domain, string $action): object
    {
        if ($action === 'start' && !$this->discovery->remote($domain, true)->supports_automatic_federation) {
            throw new ProtocolError(503, 'federation_requests_disabled');
        }
        return $this->store->transaction(function (object $state) use ($domain, $action): object {
            $intents = Store::section($state, 'outgoing_intents');
            $intent = $intents->{$domain} ?? null;
            $peer = Store::entry($state, 'peers', $domain);
            if ($action === 'start') {
                if ($intent !== null) {
                    throw new ProtocolError(409, 'federation_request_conflict');
                }
                if ($this->peers->authorized($peer)) {
                    throw new ProtocolError(409, 'federation_request_closed');
                }
                foreach (Store::section($state, 'negotiations') as $record) {
                    $this->negotiations->expire($record);
                    if ($record->requesting_domain === $domain && Negotiations::open($record)) {
                        throw new ProtocolError(409, 'federation_request_conflict');
                    }
                }
                $body = $this->administrativeBody('federation.request', $domain);
                $body->contact_emails = $this->config->contacts;
                $intents->{$domain} = Json::object(['request_id' => $body->operation_id, 'request_state' => 'pending']);
            } else {
                if ($intent === null) {
                    throw new ProtocolError(404, 'not_found');
                }
                if ($action === 'resolve') {
                    if (!in_array($intent->request_state, ['confirmed', 'rejected', 'expired', 'cancelled'], true)) {
                        throw new ProtocolError(409, 'federation_request_conflict');
                    }
                    unset($intents->{$domain});
                    return Json::object(['saved' => true]);
                }
                if ($action === 'confirm') {
                    if (isset($intent->confirmation_id)) {
                        return Json::object(['operation_id' => $intent->confirmation_id]);
                    }
                    if ($intent->request_state !== 'accepted' || ($intent->withdrawn ?? false)) {
                        throw new ProtocolError(409, 'federation_not_accepted');
                    }
                    if (Validation::timestamp($intent->expires_at, true)->getTimestamp() <= $this->clock->now()) {
                        throw new ProtocolError(409, 'federation_request_closed');
                    }
                    $this->peers->activate($state, $domain, $intent->request_id, $intent->agreement_id, false);
                    $peer->prepared_until = $intent->expires_at;
                    $body = $this->administrativeBody('federation.confirm', $domain);
                    $body->request_operation_id = $intent->request_id;
                    $body->agreement_id = $intent->agreement_id;
                    $intent->confirmation_id = $body->operation_id;
                } elseif ($action === 'cancel') {
                    if (isset($intent->confirmation_id)) {
                        throw new ProtocolError(409, 'federation_request_conflict');
                    }
                    if (isset($intent->cancellation_id)) {
                        return Json::object(['operation_id' => $intent->cancellation_id]);
                    }
                    $body = $this->administrativeBody('federation.cancel', $domain);
                    $body->request_operation_id = $intent->request_id;
                    $intent->cancellation_id = $body->operation_id;
                    $intent->withdrawn = true;
                    $peer->outgoing = false;
                    if (isset($peer->prepared_until)) {
                        $peer->authorized = false;
                    }
                    $initial = Store::section($state, 'outbox')->{$domain . '|' . $intent->request_id} ?? null;
                    if ($initial !== null && $initial->state !== 'complete') {
                        $initial->state = 'withdrawn';
                    }
                } else {
                    throw new ProtocolError(404, 'not_found');
                }
            }
            return Json::object(['operation_id' => $this->outbox->enqueue($state, $domain, $body, 'federation_requests')]);
        });
    }

    public static function base(string $operation): object
    {
        return Json::object(['protocol_version' => Config::VERSION, 'operation' => $operation, 'operation_id' => Validation::newUuid()]);
    }

    private function administrativeBody(string $type, string $domain): object
    {
        $body = self::base($type);
        $body->requesting_domain = $this->config->domain;
        $body->target_domain = $domain;
        return $body;
    }
}
