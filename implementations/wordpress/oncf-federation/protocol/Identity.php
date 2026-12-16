<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

final class Identity
{
    public readonly string $secret;
    public readonly string $public;
    public readonly string $createdAt;

    public function __construct(Config $config, Store $store, Clock $clock)
    {
        $config->validate();
        $record = $store->transaction(static function (object $state) use ($config, $clock): object {
            $identity = Store::section($state, 'identity');
            if (isset($identity->domain) && $identity->domain !== $config->domain) {
                throw new \RuntimeException('A database identity cannot be reused for a different domain.');
            }
            $identity->domain = $config->domain;
            if ($config->secretKey !== '') {
                $secret = Crypto::secret($config->secretKey);
                if (Crypto::encode(sodium_crypto_sign_publickey_from_secretkey($secret)) !== $config->publicKey || !Crypto::verify('ONCF key check', Crypto::sign('ONCF key check', $secret), $config->publicKey)) {
                    throw new \RuntimeException('ONCF_SECRET_KEY and ONCF_PUBLIC_KEY must be a matching Ed25519 pair.');
                }
                // External secrets are not copied into protocol state.
                return Json::object(['secret' => Crypto::encode($secret), 'public' => $config->publicKey, 'created_at' => $clock->timestamp()]);
            }
            if (!isset($identity->secret)) {
                $pair = sodium_crypto_sign_keypair();
                $identity->secret = Crypto::encode(sodium_crypto_sign_secretkey($pair));
                $identity->public = Crypto::encode(sodium_crypto_sign_publickey($pair));
                $identity->created_at = $clock->timestamp();
            }
            return Json::copy($identity);
        });
        $this->secret = Crypto::decode($record->secret, 64);
        $this->public = $record->public;
        $this->createdAt = $record->created_at;
    }
}
