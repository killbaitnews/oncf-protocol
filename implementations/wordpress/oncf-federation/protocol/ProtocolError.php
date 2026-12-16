<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

final class ProtocolError extends \RuntimeException
{
    public function __construct(public readonly int $http, public readonly string $protocolCode, public readonly int $retryAfter = 0)
    {
        parent::__construct($protocolCode);
    }

    public static function invalid(): self
    {
        return new self(400, 'invalid_request');
    }
}
