<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Outgoing HTTP for Daraja and the SMS provider. Production uses
 * CurlHttpClient; tests swap in a fake so no real money or SMS moves.
 */
interface HttpClient
{
    /**
     * @param array<string, string> $headers
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 15): HttpResponse;
}
