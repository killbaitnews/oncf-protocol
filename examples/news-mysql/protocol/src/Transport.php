<?php
declare(strict_types=1);

namespace Oncf;

interface Transport
{
    public function exchange(string $method, string $url, array $headers, ?string $body): HttpResponse;
}
