<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

final class Validation
{
    public static function text(object $object, string $key): string
    {
        return isset($object->{$key}) && is_string($object->{$key}) ? $object->{$key} : throw ProtocolError::invalid();
    }

    public static function positive(object $object, string $key): int
    {
        $value = $object->{$key} ?? null;
        return is_int($value) && $value > 0 && $value <= Json::MAX_INTEGER ? $value : throw ProtocolError::invalid();
    }

    public static function isUuid(?string $value): bool
    {
        return $value !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $value) === 1;
    }

    public static function uuid(object $object, string $key): string
    {
        $value = self::text($object, $key);
        return self::isUuid($value) ? $value : throw ProtocolError::invalid();
    }

    public static function newUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    public static function object(mixed $value): \stdClass
    {
        return $value instanceof \stdClass ? $value : throw ProtocolError::invalid();
    }

    public static function fields(object $object, array $allowed): void
    {
        foreach ($object as $key => $_) {
            if (!in_array($key, $allowed, true) && !preg_match('/\A(?:x_[A-Za-z0-9_]+|[a-z][a-z0-9.-]*:[A-Za-z0-9_]+)\z/D', $key)) {
                throw ProtocolError::invalid();
            }
        }
    }

    public static function domain(string $domain): string
    {
        if (strlen($domain) > 253 || !str_contains($domain, '.') || strtolower($domain) !== $domain || idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) !== $domain) {
            throw ProtocolError::invalid();
        }
        foreach (explode('.', $domain) as $label) {
            if (!preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $label)) {
                throw ProtocolError::invalid();
            }
        }
        return $domain;
    }

    public static function commentId(string $id, string $domain): string
    {
        $at = strrpos($id, '@');
        return $at !== false && $at > 0 && substr($id, $at + 1) === $domain ? $id : throw ProtocolError::invalid();
    }

    public static function timestamp(string $value, bool $seconds = false): \DateTimeImmutable
    {
        $pattern = $seconds ? '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D' : '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z\z/D';
        if (!preg_match($pattern, $value)) {
            throw ProtocolError::invalid();
        }
        try {
            $normalized = preg_replace_callback('/\.(\d+)Z$/', static fn(array $m): string => '.' . substr($m[1], 0, 6) . 'Z', $value);
            $date = new \DateTimeImmutable($normalized);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
                throw ProtocolError::invalid();
            }
            return $date;
        } catch (\Exception $e) {
            throw ProtocolError::invalid();
        }
    }

    public static function compareTimes(string $left, string $right): int
    {
        $order = self::timestamp($left)->getTimestamp() <=> self::timestamp($right)->getTimestamp();
        if ($order !== 0) {
            return $order;
        }
        preg_match('/\.(\d+)Z$/', $left, $a);
        preg_match('/\.(\d+)Z$/', $right, $b);
        $a = $a[1] ?? '';
        $b = $b[1] ?? '';
        $length = max(strlen($a), strlen($b));
        return strcmp(str_pad($a, $length, '0'), str_pad($b, $length, '0'));
    }

    public static function https(string $url, bool $endpoint = false): array
    {
        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\x7f]/', $url) || mb_strlen($url, 'UTF-8') > 2048 || ($endpoint && (isset($parts['query']) || isset($parts['fragment'])))) {
            throw ProtocolError::invalid();
        }
        if (idn_to_ascii($parts['host'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) === false && !filter_var(trim($parts['host'], '[]'), FILTER_VALIDATE_IP)) {
            throw ProtocolError::invalid();
        }
        return $parts;
    }

    public static function newsUrl(string $url): string
    {
        $parts = self::https($url);
        $host = strtolower(idn_to_ascii($parts['host'], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $parts['host']);
        $query = null;
        if (isset($parts['query'])) {
            $tracking = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'fbclid', 'gclid', 'msclkid'];
            $items = array_values(array_filter(explode('&', $parts['query']), static fn(string $item): bool => !in_array(strtolower(urldecode(explode('=', $item, 2)[0])), $tracking, true)));
            if ($items !== []) {
                $query = implode('&', $items);
            }
        }
        return 'https://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '') . ($query === null ? '' : '?' . $query);
    }

    public static function contacts(mixed $contacts): void
    {
        if (!is_array($contacts) || count($contacts) > 5) {
            throw ProtocolError::invalid();
        }
        foreach ($contacts as $value) {
            if (!is_string($value) || mb_strlen($value, 'UTF-8') > 254 || !preg_match('/\A[^\s@]+@[^\s@]+\z/Du', $value)) {
                throw ProtocolError::invalid();
            }
        }
    }

    public static function cidr(mixed $cidr): void
    {
        if (!is_string($cidr)) {
            throw ProtocolError::invalid();
        }
        $parts = explode('/', $cidr);
        $packed = @inet_pton($parts[0]);
        if ($packed === false || count($parts) > 2 || (isset($parts[1]) && (!ctype_digit($parts[1]) || (int) $parts[1] > strlen($packed) * 8))) {
            throw ProtocolError::invalid();
        }
    }

    public static function comment(\stdClass $comment, bool $create, string $type, string $sender): void
    {
        $required = ['id', 'original_domain', 'news_url', 'author_id', 'author_name', 'content', 'published_at', 'language'];
        $allowed = $create ? [...$required, 'comment_url', 'in_reply_to', 'bot', 'updated_at', 'upvotes', 'downvotes', 'images', 'videos', 'links'] : ($type === 'content' ? ['id', 'content', 'language', 'comment_url', 'images', 'videos', 'links', 'updated_at'] : ['id', 'upvotes', 'downvotes']);
        self::fields($comment, $allowed);
        self::text($comment, 'id');
        if ($create) {
            foreach ($required as $field) {
                self::text($comment, $field);
            }
            if ($comment->original_domain !== $sender || $comment->author_id === '' || str_contains($comment->author_id, '@')) {
                throw ProtocolError::invalid();
            }
            self::commentId($comment->id, $sender);
        } elseif ($type === 'content') {
            self::text($comment, 'updated_at');
            if (array_intersect(array_keys(get_object_vars($comment)), ['content', 'language', 'comment_url', 'images', 'videos', 'links']) === []) {
                throw ProtocolError::invalid();
            }
        } elseif (!property_exists($comment, 'upvotes') && !property_exists($comment, 'downvotes')) {
            throw ProtocolError::invalid();
        }
        foreach ($comment as $field => $value) {
            if (!in_array($field, $allowed, true)) {
                continue;
            }
            if ($value === null && !$create && $field === 'comment_url') {
                continue;
            }
            if (in_array($field, ['upvotes', 'downvotes'], true)) {
                if (!is_int($value) || $value < 0 || $value > Json::MAX_INTEGER) {
                    throw ProtocolError::invalid();
                }
            } elseif ($field === 'bot') {
                if (!is_bool($value)) {
                    throw ProtocolError::invalid();
                }
            } elseif (in_array($field, ['images', 'videos', 'links'], true)) {
                self::media($value, $field);
            } else {
                if (!is_string($value)) {
                    throw ProtocolError::invalid();
                }
                if ($field === 'content' && mb_strlen($value, 'UTF-8') > 20000) {
                    throw new ProtocolError(413, 'payload_too_large');
                }
                if ($field === 'author_name' && mb_strlen($value, 'UTF-8') > 200) {
                    throw ProtocolError::invalid();
                }
                if (in_array($field, ['news_url', 'comment_url'], true)) {
                    self::https($value);
                }
                if (in_array($field, ['published_at', 'updated_at'], true)) {
                    self::timestamp($value);
                }
                if ($field === 'in_reply_to') {
                    self::commentId($value, $sender);
                }
                if ($field === 'language' && !self::language($value)) {
                    throw ProtocolError::invalid();
                }
            }
        }
        if ($create && isset($comment->updated_at) && self::compareTimes($comment->updated_at, $comment->published_at) < 0) {
            throw ProtocolError::invalid();
        }
    }

    private static function language(string $tag): bool
    {
        $grandfathered = ['en-gb-oed', 'i-ami', 'i-bnn', 'i-default', 'i-enochian', 'i-hak', 'i-klingon', 'i-lux', 'i-mingo', 'i-navajo', 'i-pwn', 'i-tao', 'i-tay', 'i-tsu', 'sgn-be-fr', 'sgn-be-nl', 'sgn-ch-de', 'art-lojban', 'cel-gaulish', 'no-bok', 'no-nyn', 'zh-guoyu', 'zh-hakka', 'zh-min', 'zh-min-nan', 'zh-xiang'];
        if (in_array(strtolower($tag), $grandfathered, true)) {
            return true;
        }
        return preg_match('/\A(?:(?:[a-z]{2,3}(?:-[a-z]{3}){0,3}|[a-z]{4}|[a-z]{5,8})(?:-[a-z]{4})?(?:-(?:[a-z]{2}|[0-9]{3}))?(?:-(?:[a-z0-9]{5,8}|[0-9][a-z0-9]{3}))*(?:-[0-9a-wy-z](?:-[a-z0-9]{2,8})+)*(?:-x(?:-[a-z0-9]{1,8})+)?|x(?:-[a-z0-9]{1,8})+)\z/Di', $tag) === 1;
    }

    private static function media(mixed $items, string $kind): void
    {
        if (!is_array($items)) {
            throw ProtocolError::invalid();
        }
        if (count($items) > ($kind === 'videos' ? 5 : 10)) {
            throw new ProtocolError(413, 'payload_too_large');
        }
        $allowed = $kind === 'links' ? ['url', 'title', 'description'] : ($kind === 'images' ? ['url', 'mime_type', 'title', 'alt'] : ['url', 'mime_type', 'title']);
        foreach ($items as $item) {
            self::object($item);
            self::fields($item, $allowed);
            self::https(self::text($item, 'url'));
            if ($kind !== 'links' && !preg_match('~\A[a-zA-Z0-9!#$&^_.+-]+/[a-zA-Z0-9!#$&^_.+-]+\z~D', self::text($item, 'mime_type'))) {
                throw ProtocolError::invalid();
            }
            foreach ($item as $field => $value) {
                if (in_array($field, $allowed, true) && !is_string($value)) {
                    throw ProtocolError::invalid();
                }
            }
        }
    }
}
