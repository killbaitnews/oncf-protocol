<?php
declare(strict_types=1);

namespace Demo;

use Oncf\{Application, Config, HttpRequest, Json, Store, Validation};

final class Worker
{
    public function __construct(private Application $app) {}

    public function admin(string $route, object $body = new \stdClass()): object
    {
        $response = $this->app->admin->handle(new HttpRequest('POST', '/admin/oncf/' . $route,
            ['Authorization' => 'Bearer ' . $this->app->config->adminToken, 'Content-Type' => 'application/json'], Json::encode($body)));
        $result = Json::parse($response->body);
        if ($response->status !== 200) {
            throw new \RuntimeException($route . ': ' . ($result->code ?? 'error'));
        }
        return $result;
    }

    public function tick(): void
    {
        $this->app->outbox->tick();
        $intents = $this->app->store->transaction(static fn(object $state): object => Json::copy(Store::section($state, 'outgoing_intents')));
        foreach ($intents as $domain => $intent) {
            if (($intent->request_state ?? '') === 'accepted' && !isset($intent->confirmation_id) && !($intent->withdrawn ?? false)) {
                if (Validation::timestamp($intent->expires_at, true)->getTimestamp() <= $this->app->clock->now()) {
                    continue;
                }
                $links = (object) array_fill_keys(Config::LINKS, false);
                foreach (Config::LINKS as $field) {
                    $links->{$field} = $this->app->config->capabilities[$field];
                }
                try {
                    $this->admin('peers/' . $domain . '/rules', (object) ['agreement_id' => $intent->agreement_id, 'links' => $links]);
                    $this->admin('requests/' . $domain . '/confirm');
                } catch (\RuntimeException $e) {
                    error_log('ONCF demo: ' . $e->getMessage());
                }
            }
        }
        $peers = $this->app->store->transaction(static fn(object $state): object => Json::copy(Store::section($state, 'peers')));
        foreach ($peers as $domain => $peer) {
            if ($this->app->peers->authorized($peer) && !isset($peer->prepared_until) && !($peer->outgoing ?? false) && !($peer->demo_paused ?? false)) {
                try {
                    $this->admin('peers/' . $domain . '/enable-outgoing');
                } catch (\RuntimeException $e) {
                    // Keep the relationship pending until signed current health agrees.
                    error_log('ONCF demo: ' . $e->getMessage());
                }
            }
        }
        $this->app->store->transaction(function (object $state): void {
            foreach (Store::section($state, 'negotiations') as $record) {
                $this->app->negotiations->expire($record);
            }
            (new Site($this->app))->exportNew($state);
        });
    }
}
