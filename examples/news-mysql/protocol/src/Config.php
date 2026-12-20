<?php
declare(strict_types=1);

namespace Oncf;

final class Config
{
    public const VERSION = '1.0.0-draft.3';
    public const LINKS = ['links_to_original_comment', 'links_to_original_website', 'links_to_original_author_profile'];
    public string $domain = 'localhost.example';
    public string $keyId = 'ed25519-1';
    public string $secretKey = '';
    public string $publicKey = '';
    public string $adminToken = '';
    public string $database;
    public bool $automaticFederation = true;
    /** Test nodes only: deliberately deviates from mandatory manual approval. */
    public bool $testingAutoApprove = false;
    public int $requestsPerMinute = 600;
    public array $contacts = [];
    public array $languages = ['und'];
    public array $additionalKeys = [];
    public array $trustedProxies = [];
    public array $capabilities = [
        'supports_new_comments' => true, 'supports_deletions' => true,
        'supports_edits' => true, 'supports_vote_updates' => true,
        'supports_images' => true, 'supports_videos' => true, 'supports_links' => true,
        'links_to_original_comment' => true, 'links_to_original_website' => true,
        'links_to_original_author_profile' => false,
    ];

    public function __construct()
    {
        $this->database = dirname(__DIR__) . '/data/oncf.sqlite';
    }

    public static function environment(): self
    {
        $config = new self();
        foreach (['ONCF_DOMAIN' => 'domain', 'ONCF_KEY_ID' => 'keyId', 'ONCF_SECRET_KEY' => 'secretKey', 'ONCF_PUBLIC_KEY' => 'publicKey', 'ONCF_ADMIN_TOKEN' => 'adminToken', 'ONCF_DATABASE' => 'database'] as $name => $property) {
            if (($value = getenv($name)) !== false) {
                $config->{$property} = $value;
            }
        }
        if (($value = getenv('ONCF_AUTOMATIC_FEDERATION')) !== false) {
            $config->automaticFederation = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? throw new \RuntimeException('Invalid ONCF_AUTOMATIC_FEDERATION value.');
        }
        if (($value = getenv('ONCF_REQUESTS_PER_MINUTE')) !== false) {
            if (!ctype_digit($value)) {
                throw new \RuntimeException('ONCF_REQUESTS_PER_MINUTE must be a nonnegative integer.');
            }
            $config->requestsPerMinute = (int) $value;
        }
        foreach (['ONCF_CONTACT_EMAILS' => 'contacts', 'ONCF_LANGUAGES' => 'languages', 'ONCF_TRUSTED_PROXIES' => 'trustedProxies', 'ONCF_ADDITIONAL_KEYS' => 'additionalKeys'] as $name => $property) {
            if (($value = getenv($name)) !== false) {
                $decoded = Json::parse($value);
                if (!is_array($decoded)) {
                    throw new \RuntimeException($name . ' must be a JSON array.');
                }
                $config->{$property} = $decoded;
            }
        }
        if (($value = getenv('ONCF_CAPABILITIES')) !== false) {
            $caps = Json::parse($value);
            if (!$caps instanceof \stdClass) {
                throw new \RuntimeException('ONCF_CAPABILITIES must be a JSON object.');
            }
            foreach ($caps as $name => $enabled) {
                if (!array_key_exists($name, $config->capabilities) || !is_bool($enabled)) {
                    throw new \RuntimeException('Invalid capability configuration.');
                }
                $config->capabilities[$name] = $enabled;
            }
        }
        $config->validate();
        return $config;
    }

    public function validate(): void
    {
        Validation::domain($this->domain);
        Validation::contacts($this->contacts);
        if (!$this->capabilities['supports_new_comments'] || !$this->capabilities['supports_deletions']) {
            throw new \RuntimeException('Mandatory ONCF capabilities cannot be disabled.');
        }
        foreach ($this->trustedProxies as $range) {
            Validation::cidr($range);
        }
    }
}
