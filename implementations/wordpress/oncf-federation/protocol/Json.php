<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

/** Strict JSON parser: preserves objects, detects duplicate decoded keys, rejects unsafe numbers. */
final class Json
{
    public const MAX_INTEGER = 9007199254740991;
    private int $offset = 0;

    private function __construct(private readonly string $input) {}

    public static function parse(string $input, int $depthLimit = 96): mixed
    {
        if (!mb_check_encoding($input, 'UTF-8')) {
            throw ProtocolError::invalid();
        }
        $parser = new self($input);
        $parser->depthLimit = $depthLimit;
        $value = $parser->value(0);
        $parser->space();
        if ($parser->offset !== strlen($input)) {
            throw ProtocolError::invalid();
        }
        return $value;
    }

    public static function object(array $fields = []): \stdClass
    {
        return (object) $fields;
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function copy(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $copy = $value instanceof JsonObject ? new JsonObject() : new \stdClass();
            foreach ($value as $key => $member) {
                if ($copy instanceof JsonObject) {
                    $copy->set((string) $key, self::copy($member));
                } else {
                    $copy->{$key} = self::copy($member);
                }
            }
            return $copy;
        }
        return is_array($value) ? array_map(self::copy(...), $value) : $value;
    }

    public static function canonical(mixed $value): string
    {
        if ($value instanceof \stdClass) {
            $keys = $value instanceof JsonObject ? $value->keys() : array_map(strval(...), array_keys(get_object_vars($value)));
            usort($keys, strcmp(...)); // Valid UTF-8 byte order equals Unicode scalar order.
            $pairs = [];
            foreach ($keys as $key) {
                $pairs[] = self::quote($key) . ':' . self::canonical($value instanceof JsonObject ? $value->get($key) : $value->{$key});
            }
            return '{' . implode(',', $pairs) . '}';
        }
        if (is_array($value) && array_is_list($value)) {
            return '[' . implode(',', array_map(self::canonical(...), $value)) . ']';
        }
        if (is_string($value)) {
            return self::quote($value);
        }
        if (is_int($value) && $value >= 0 && $value <= self::MAX_INTEGER) {
            return (string) $value;
        }
        return match ($value) {
            null => 'null', true => 'true', false => 'false',
            default => throw ProtocolError::invalid(),
        };
    }

    public static function fingerprint(mixed $value): string
    {
        return hash('sha256', self::canonical($value));
    }

    private static function quote(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw ProtocolError::invalid();
        }
        $escaped = preg_replace_callback('/[\x00-\x1f"\\\\]/', static fn(array $m): string => match ($m[0]) {
            '"' => '\\"', '\\' => '\\\\', default => sprintf('\\u%04x', ord($m[0])),
        }, $value);
        return '"' . $escaped . '"';
    }

    private function space(): void
    {
        $this->offset += strspn($this->input, " \r\n\t", $this->offset);
    }

    private int $depthLimit = 96;

    private function value(int $depth): mixed
    {
        if ($depth > $this->depthLimit) {
            throw ProtocolError::invalid();
        }
        $this->space();
        $char = $this->input[$this->offset] ?? '';
        if ($char === '{' || $char === '[') {
            $object = $char === '{';
            $result = $object ? new \stdClass() : [];
            $end = $object ? '}' : ']';
            $this->offset++;
            $this->space();
            if (($this->input[$this->offset] ?? '') === $end) {
                $this->offset++;
                return $result;
            }
            while (true) {
                if ($object) {
                    $this->space();
                    $key = $this->string();
                    if ($result instanceof JsonObject ? $result->has($key) : property_exists($result, $key)) {
                        throw ProtocolError::invalid();
                    }
                    $this->space();
                    if (($this->input[$this->offset++] ?? '') !== ':') {
                        throw ProtocolError::invalid();
                    }
                    try {
                        if (str_starts_with($key, "\0") && !$result instanceof JsonObject) {
                            $result = new JsonObject(get_object_vars($result));
                        }
                        $member = $this->value($depth + 1);
                        if ($result instanceof JsonObject) {
                            $result->set($key, $member);
                        } else {
                            $result->{$key} = $member;
                        }
                    } catch (\Error $e) {
                        throw ProtocolError::invalid();
                    }
                } else {
                    $result[] = $this->value($depth + 1);
                }
                $this->space();
                $separator = $this->input[$this->offset++] ?? '';
                if ($separator === $end) {
                    return $result;
                }
                if ($separator !== ',') {
                    throw ProtocolError::invalid();
                }
            }
        }
        if ($char === '"') {
            return $this->string();
        }
        foreach (['true' => true, 'false' => false, 'null' => null] as $token => $value) {
            if (substr($this->input, $this->offset, strlen($token)) === $token) {
                $this->offset += strlen($token);
                return $value;
            }
        }
        if (preg_match('/\G-?(?:0|[1-9][0-9]*)/A', $this->input, $match, 0, $this->offset)) {
            $token = $match[0];
            $this->offset += strlen($token);
            if ($token !== '-0' && (str_starts_with($token, '-') || strlen($token) > 16 || (strlen($token) === 16 && strcmp($token, (string) self::MAX_INTEGER) > 0))) {
                throw ProtocolError::invalid();
            }
            return (int) $token;
        }
        throw ProtocolError::invalid();
    }

    private function string(): string
    {
        $start = $this->offset;
        if (($this->input[$this->offset++] ?? '') !== '"') {
            throw ProtocolError::invalid();
        }
        while (isset($this->input[$this->offset])) {
            $char = $this->input[$this->offset++];
            if ($char === '\\') {
                $this->offset++;
            } elseif ($char === '"') {
                try {
                    return json_decode(substr($this->input, $start, $this->offset - $start), false, 128, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw ProtocolError::invalid();
                }
            }
        }
        throw ProtocolError::invalid();
    }
}
