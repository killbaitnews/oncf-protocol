<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

interface Transport
{
    public function exchange(string $method, string $url, array $headers, ?string $body): HttpResponse;
}
