<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

/** Preserve valid JSON keys beginning with NUL, which PHP native object properties cannot hold. */
final class JsonObject extends \stdClass implements \IteratorAggregate, \JsonSerializable
{
    public function __construct(private array $members = []) {}

    public function set(string $key, mixed $value): void
    {
        $this->members[$key] = $value;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->members);
    }

    public function get(string $key): mixed
    {
        return $this->members[$key];
    }

    public function keys(): array
    {
        return array_map(strval(...), array_keys($this->members));
    }

    public function getIterator(): \Traversable
    {
        yield from $this->members;
    }

    public function jsonSerialize(): mixed
    {
        return $this->members;
    }
}
