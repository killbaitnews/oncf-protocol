<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

final class Crypto
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode(string $value, ?int $length = null): string
    {
        if (!preg_match('/\A[A-Za-z0-9_-]+\z/D', $value)) {
            throw new ProtocolError(401, 'invalid_signature');
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false || self::encode($decoded) !== $value || ($length !== null && strlen($decoded) !== $length)) {
            throw new ProtocolError(401, 'invalid_signature');
        }
        return $decoded;
    }

    public static function sign(string $canonical, string $secret): string
    {
        return self::encode(sodium_crypto_sign_detached($canonical, $secret));
    }

    public static function secret(string $encoded): string
    {
        $secret = self::decode($encoded);
        if (strlen($secret) === 32) {
            return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($secret));
        }
        if (strlen($secret) !== 64) {
            throw new \RuntimeException('An Ed25519 secret must be a 32-byte seed or a 64-byte Sodium secret.');
        }
        return $secret;
    }

    public static function verify(string $canonical, string $signature, string $public): bool
    {
        try {
            return sodium_crypto_sign_verify_detached(self::decode($signature, 64), $canonical, self::decode($public, 32));
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function request(string $version, string $method, string $path, string $sender, string $receiver, string $key, string $timestamp, string $nonce, string $hash, string $id): string
    {
        return implode("\n", ['ONCF-SIGNATURE-V1', $version, strtoupper($method), $path, $sender, $receiver, $key, $timestamp, $nonce, $hash, $id]);
    }

    public static function response(string $version, int $status, string $method, string $path, string $sender, string $receiver, string $key, string $timestamp, string $id, string $hash): string
    {
        return implode("\n", ['ONCF-RESPONSE-V1', $version, (string) $status, strtoupper($method), $path, $sender, $receiver, $key, $timestamp, $id, $hash]);
    }

    public static function fresh(string $timestamp, Clock $clock): void
    {
        try {
            $time = Validation::timestamp($timestamp, true)->getTimestamp();
        } catch (ProtocolError $e) {
            throw new ProtocolError(401, 'invalid_signature');
        }
        if ($time < $clock->now() - 300 || $time > $clock->now() + 60) {
            throw new ProtocolError(401, 'invalid_signature');
        }
    }
}
