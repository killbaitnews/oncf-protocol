<?php
declare(strict_types=1);

namespace Oncf;

class Clock
{
    public function now(): int
    {
        return time();
    }

    public function timestamp(?int $time = null): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time ?? $this->now());
    }
}
