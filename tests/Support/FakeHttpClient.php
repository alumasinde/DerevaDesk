<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\HttpClient;
use App\Support\HttpResponse;

/** Answers HTTP calls from a script, by URL fragment, and remembers what was asked. Never touches the network. */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $requests = [];

    /** @param array<string, HttpResponse> $responses URL fragment => response */
    public function __construct(public array $responses = [])
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 15): HttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        foreach ($this->responses as $fragment => $response) {
            if (str_contains($url, $fragment)) {
                return $response;
            }
        }
        return new HttpResponse(0, '', 'no fake response for ' . $url);
    }

    /** @param array<string, mixed> $data */
    public static function json(array $data, int $status = 200): HttpResponse
    {
        return new HttpResponse($status, (string) json_encode($data));
    }
}
