<?php
declare(strict_types=1);

namespace Oncf;

final class Application
{
    public readonly Store $store;
    public readonly Identity $identity;
    public readonly Peers $peers;
    public readonly Operations $operations;
    public readonly Negotiations $negotiations;
    public readonly Discovery $discovery;
    public readonly Client $client;
    public readonly Outbox $outbox;
    public readonly Gateway $gateway;
    public readonly Admin $admin;
    public readonly Clock $clock;

    public function __construct(public readonly Config $config, ?Clock $clock = null, ?Transport $transport = null, ?Store $store = null)
    {
        $this->clock = $clock ?? new Clock();
        $transport ??= new PublicHttp();
        $this->store = $store ?? new Store($config->database);
        $this->identity = new Identity($config, $this->store, $this->clock);
        $this->peers = new Peers($config, $this->clock);
        $this->operations = new Operations($config, $this->peers, $this->clock);
        $this->negotiations = new Negotiations($config, $this->peers, $this->clock);
        $this->discovery = new Discovery($config, $this->store, $this->identity, $this->clock, $transport);
        $this->client = new Client($config, $this->identity, $this->discovery, $this->clock, $transport);
        $this->outbox = new Outbox($config, $this->store, $this->peers, $this->client, $this->clock, $this->operations);
        $this->gateway = new Gateway($config, $this->store, $this->identity, $this->clock, $this->discovery, $this->peers, $this->operations, $this->negotiations);
        $this->admin = new Admin($config, $this->store, $this->peers, $this->negotiations, $this->outbox, $this->discovery, $this->clock);
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        if (str_starts_with($request->path(), '/admin/oncf/')) {
            return $this->admin->handle($request);
        }
        return $this->gateway->handle($request);
    }

    public function source(string $remote, ?string $forwarded): string
    {
        $trusted = function (string $ip): bool {
            foreach ($this->config->trustedProxies as $range) {
                if (Peers::inCidr($ip, $range)) {
                    return true;
                }
            }
            return false;
        };
        if (!$trusted($remote) || $forwarded === null) {
            return $remote;
        }
        $chain = array_map(trim(...), explode(',', $forwarded));
        if (count($chain) > 32) {
            throw ProtocolError::invalid();
        }
        $source = $remote;
        foreach (array_reverse($chain) as $hop) {
            if (!filter_var($hop, FILTER_VALIDATE_IP)) {
                throw ProtocolError::invalid();
            }
            if (!$trusted($source)) {
                break;
            }
            $source = $hop;
        }
        return $source;
    }
}
