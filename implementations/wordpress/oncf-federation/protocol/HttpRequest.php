<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

final class HttpRequest
{
    /** @param array<string,list<string>|string> $headers */
    public function __construct(public string $method, public string $target, public array $headers, public string $body, public string $source = '127.0.0.1')
    {
        $normalized = [];
        foreach ($headers as $name => $values) {
            $key = strtolower($name);
            $normalized[$key] = [...($normalized[$key] ?? []), ...(is_array($values) ? $values : [$values])];
        }
        $this->headers = $normalized;
    }

    public function path(): string
    {
        return explode('?', $this->target, 2)[0];
    }

    public function header(string $name): string
    {
        $values = $this->headers[strtolower($name)] ?? [];
        if (count($values) !== 1 || !is_string($values[0]) || $values[0] === '' || trim($values[0]) !== $values[0] || strpbrk($values[0], "\r\n") !== false || (str_starts_with(strtolower($name), 'oncf-') && str_contains($values[0], ','))) {
            throw new ProtocolError(401, 'invalid_signature');
        }
        return $values[0];
    }
}
