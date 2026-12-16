<?php
declare(strict_types=1);

namespace ONCF\WordPress\Protocol;

final class HttpResponse
{
    public function __construct(public int $status, public array $headers, public string $body) {}

    public function header(string $name): string
    {
        $request = new HttpRequest('POST', '/', $this->headers, '');
        return $request->header($name);
    }
}
