<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

try {
    [$app, $pdo] = demo_runtime();
    $command = $argv[1] ?? 'help';
    $worker = new Demo\Worker($app);
    if ($command === 'check') {
        echo 'OK · PHP ' . PHP_VERSION . ' · MySQL ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . ' · ' . $app->config->domain . PHP_EOL;
        echo 'Discovery: https://' . $app->config->domain . '/.well-known/oncf.json' . PHP_EOL;
    } elseif ($command === 'worker-once') {
        $name = 'oncf-demo-' . substr(hash('sha256', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) {
            exit(0); // Another cron run still owns the worker lease.
        }
        try {
            $worker->tick();
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$name]);
        }
    } elseif (in_array($command, ['pause', 'resume', 'revoke'], true)) {
        $domain = Oncf\Validation::domain($argv[2] ?? '');
        $app->store->transaction(static function (object $state) use ($domain, $command): void {
            Oncf\Store::entry($state, 'peers', $domain)->demo_paused = $command !== 'resume';
        });
        $worker->admin('peers/' . $domain . '/' . ($command === 'resume' ? 'enable-outgoing' : $command));
        echo 'OK' . PHP_EOL;
    } elseif ($command === 'link') {
        $domain = Oncf\Validation::domain($argv[2] ?? '');
        if ($domain === $app->config->domain) {
            throw new InvalidArgumentException('You cannot link the node to itself.');
        }
        $result = $worker->admin('requests/' . $domain . '/start');
        echo Oncf\Json::encode($result) . PHP_EOL;
        echo 'Request queued. Run the cron worker on both nodes.' . PHP_EOL;
    } elseif ($command === 'status') {
        $state = $app->store->transaction(static function (object $state): object {
            $queue = [];
            foreach (Oncf\Store::section($state, 'outbox') as $item) {
                $queue[] = ['domain' => $item->domain, 'state' => $item->state, 'attempts' => $item->attempts, 'error' => $item->last_error ?? null, 'code' => $item->result->body->code ?? null];
            }
            return (object) ['peers' => Oncf\Store::section($state, 'peers'), 'intents' => Oncf\Store::section($state, 'outgoing_intents'), 'outbox' => $queue];
        });
        echo json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    } else {
        echo "php bin/site.php check|worker-once|status|link <domain>|pause <domain>|resume <domain>|revoke <domain>\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'ONCF demo: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
