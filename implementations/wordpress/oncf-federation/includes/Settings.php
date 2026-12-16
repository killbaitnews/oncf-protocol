<?php
declare(strict_types=1);
namespace ONCF\WordPress;

use ONCF\WordPress\Protocol\{Config, Crypto, Json, Validation};

final class Settings
{
    public const OPTION = 'oncf_wp_settings';
    public static function defaults(): array {
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        return ['enabled' => false, 'domain' => $host, 'key_id' => 'wordpress-ed25519-1', 'secret' => '', 'public' => '',
            'automatic' => true, 'rate' => 600, 'contacts' => [], 'languages' => [str_replace('_', '-', get_bloginfo('language') ?: 'en')],
            'proxies' => [], 'keys' => [], 'capabilities' => (new Config())->capabilities,
            'post_types' => ['post', 'page'], 'share_existing' => false, 'worker_batch' => 10,
            'import_language_mode' => 'selected', 'import_languages' => [self::baseLanguage(get_bloginfo('language') ?: 'en')], 'import_unknown_language' => false];
    }
    public static function get(): array { return array_replace(self::defaults(), (array) get_option(self::OPTION, [])); }
    public static function baseLanguage(string $tag): string {
        $base = strtolower(explode('-', str_replace('_', '-', $tag))[0]);
        // Private-use and unrecognized legacy prefixes have no selectable base language.
        return preg_match('/\A[a-z]{2,8}\z/', $base) ? $base : 'und';
    }
    public static function acceptsImportedLanguage(string $tag): bool {
        $s = self::get();
        if ($s['import_language_mode'] === 'all') { return true; }
        $base = self::baseLanguage($tag);
        return $base === 'und' ? (bool) $s['import_unknown_language'] : in_array($base, $s['import_languages'], true);
    }
    public static function directoryLanguages(): string {
        $s = self::get();
        if ($s['import_language_mode'] === 'all') { return '*'; }
        $codes = $s['import_languages'];
        if ($s['import_unknown_language']) { $codes[] = 'und'; }
        $codes = array_values(array_unique($codes)); sort($codes, SORT_STRING);
        return implode(', ', $codes);
    }
    public static function importLanguageOptions(): array {
        $codes = array_merge(['en'], self::get()['import_languages'], self::get()['languages'], \ResourceBundle::getLocales('') ?: []);
        $options = [];
        foreach ($codes as $tag) {
            $base = self::baseLanguage($tag);
            if ($base === 'und' || $base === 'root') { continue; }
            $options[$base] = \Locale::getDisplayLanguage($base, 'en') . ' (' . $base . ')';
        }
        asort($options, SORT_NATURAL | SORT_FLAG_CASE); return $options;
    }
    public static function requirements(): array {
        $errors = [];
        if (PHP_VERSION_ID < 80200 || PHP_INT_SIZE !== 8) { $errors[] = 'A 64-bit PHP 8.2 or newer runtime is required.'; }
        foreach (['curl', 'intl', 'mbstring', 'sodium'] as $extension) {
            if (!extension_loaded($extension)) { $errors[] = 'Required PHP extension is missing: ' . $extension; }
        }
        return $errors;
    }
    public static function config(?array $settings = null): Config {
        $s = $settings ?? self::get(); $config = new Config();
        $config->domain = $s['domain']; $config->database = 'wordpress:' . get_current_blog_id();
        $config->keyId = $s['key_id']; $config->secretKey = $s['secret']; $config->publicKey = $s['public'];
        $config->adminToken = hash_hmac('sha256', 'oncf-local-admin', wp_salt('auth'));
        $config->automaticFederation = (bool) $s['automatic']; $config->requestsPerMinute = (int) $s['rate'];
        $config->contacts = $s['contacts']; $config->languages = $s['languages']; $config->trustedProxies = $s['proxies'];
        $config->additionalKeys = $s['keys']; $config->capabilities = $s['capabilities'];
        // Opaque remote author IDs do not define a profile URL in the protocol.
        $config->capabilities['links_to_original_author_profile'] = false;
        $config->validate(); return $config;
    }
    public static function parse(array $input): array {
        $old = self::get(); $s = $old;
        foreach (['enabled', 'automatic', 'share_existing'] as $key) { $s[$key] = !empty($input[$key]); }
        $s['domain'] = Validation::domain(trim((string) ($input['domain'] ?? '')));
        $s['key_id'] = trim((string) ($input['key_id'] ?? ''));
        if (!preg_match('/\A[\x21-\x7e]+\z/', $s['key_id']) || str_contains($s['key_id'], ',')) { throw new \RuntimeException('The key ID must be a nonempty ASCII header-safe identifier.'); }
        foreach (['rate' => [0, 100000], 'worker_batch' => [1, 50]] as $key => [$min, $max]) {
            $number = filter_var($input[$key] ?? null, FILTER_VALIDATE_INT);
            if ($number === false || $number < $min || $number > $max) { throw new \RuntimeException('Invalid value for ' . $key . '.'); }
            $s[$key] = $number;
        }
        foreach (['contacts', 'languages', 'proxies', 'keys'] as $key) {
            $value = Json::parse((string) ($input[$key] ?? '[]'));
            if (!is_array($value)) { throw new \RuntimeException($key . ' must be a JSON array.'); }
            $s[$key] = $value;
        }
        foreach (['languages', 'proxies'] as $key) { foreach ($s[$key] as $value) { if (!is_string($value)) { throw new \RuntimeException($key . ' must contain strings.'); } } }
        if (!$s['languages']) { throw new \RuntimeException('At least one comment language is required.'); }
        $s['import_language_mode'] = (string) ($input['import_language_mode'] ?? $old['import_language_mode']);
        if (!in_array($s['import_language_mode'], ['all', 'selected'], true)) { throw new \RuntimeException('Choose all languages or selected languages for imported comments.'); }
        $selected = $input['import_languages'] ?? [];
        if (!is_array($selected)) { throw new \RuntimeException('Imported comment languages must be a list of base language codes.'); }
        $s['import_languages'] = [];
        foreach ($selected as $code) {
            if (!is_string($code) || !preg_match('/\A[a-z]{2,8}\z/', $code) || $code === 'und') { throw new \RuntimeException('Select base languages without regional or script variants. Use the separate option for unknown languages.'); }
            $s['import_languages'][] = $code;
        }
        $s['import_languages'] = array_values(array_unique($s['import_languages']));
        $s['import_unknown_language'] = !empty($input['import_unknown_language']);
        if ($s['import_language_mode'] === 'selected' && !$s['import_languages'] && !$s['import_unknown_language']) { throw new \RuntimeException('Select at least one imported comment language, allow unknown languages, or choose all languages.'); }
        $s['post_types'] = array_values(array_intersect(['post', 'page'], (array) ($input['post_types'] ?? [])));
        if (!$s['post_types']) { throw new \RuntimeException('Enable posts, pages, or both.'); }
        $caps = (new Config())->capabilities;
        foreach ($caps as $name => $_) { $caps[$name] = in_array($name, ['supports_new_comments', 'supports_deletions'], true) || !empty($input['capabilities'][$name]); }
        $caps['links_to_original_author_profile'] = false; $s['capabilities'] = $caps;
        $s['public'] = trim((string) ($input['public'] ?? ''));
        if (trim((string) ($input['secret'] ?? '')) !== '') { $s['secret'] = trim($input['secret']); }
        if (!empty($input['use_managed_key'])) { $s['secret'] = ''; $s['public'] = ''; }
        if ($s['secret'] !== '') {
            $secret = Crypto::secret($s['secret']);
            if (Crypto::encode(sodium_crypto_sign_publickey_from_secretkey($secret)) !== $s['public']) { throw new \RuntimeException('The external secret and public key must match.'); }
        } elseif ($s['public'] !== '') { throw new \RuntimeException('An external public key requires its matching secret key.'); }
        if ($s['enabled'] && wp_parse_url(home_url('/'), PHP_URL_SCHEME) !== 'https') { throw new \RuntimeException('The public WordPress home URL must use HTTPS before federation can be enabled.'); }
        if (self::requirements()) { throw new \RuntimeException(implode(' ', self::requirements())); }
        self::config($s); return $s;
    }
}
