<?php

declare(strict_types=1);

namespace Coronet\Tests\Support;

use Coronet\HttpRequest;
use Coronet\HttpResponse;
use Coronet\HttpTransport;
use RuntimeException;

class MockTransport implements HttpTransport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<HttpResponse> */
    private array $queue = [];

    /** @var (callable(HttpRequest): HttpResponse)|null */
    private $handler = null;

    public function enqueue(mixed $body = [], int $status = 200, array $headers = []): void
    {
        if (is_string($body)) {
            $encoded = $body;
        } elseif ($body === null) {
            $encoded = '';
        } else {
            $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                $encoded = '';
            }
        }
        $this->queue[] = new HttpResponse($status, $encoded, $headers);
    }

    public function onSend(callable $handler): void
    {
        $this->handler = $handler;
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        if ($this->handler !== null) {
            $result = ($this->handler)($request);
            if ($result instanceof HttpResponse) {
                return $result;
            }
        }
        if ($this->queue === []) {
            throw new RuntimeException('MockTransport: no queued response for ' . $request->method . ' ' . $request->url);
        }

        return array_shift($this->queue);
    }

    public function request(int $index = 0): HttpRequest
    {
        if (!isset($this->requests[$index])) {
            throw new RuntimeException('MockTransport: no request at index ' . $index);
        }

        return $this->requests[$index];
    }

    public function lastRequest(): HttpRequest
    {
        if ($this->requests === []) {
            throw new RuntimeException('MockTransport: no requests recorded');
        }

        return $this->requests[count($this->requests) - 1];
    }

    public function count(): int
    {
        return count($this->requests);
    }
}
