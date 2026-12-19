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

    /** @var list<array{status: int, body: string, headers: array<string, string>, chunks: list<string>}> */
    private array $streamQueue = [];

    /** @var (callable(HttpRequest): HttpResponse)|null */
    private $handler = null;

    /** @var (callable(HttpRequest, callable(string): (bool|void)): ?HttpResponse)|null */
    private $streamHandler = null;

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

    /**
     * Queues a scripted streaming response.
     *
     * @param string|list<string> $chunks
     * @param array<string, string> $headers
     */
    public function enqueueStream(string|array $chunks, int $status = 200, array $headers = []): void
    {
        $list = is_string($chunks) ? [$chunks] : array_values($chunks);
        $this->streamQueue[] = [
            'status' => $status,
            'body' => $status >= 400 ? implode('', $list) : '',
            'headers' => $headers,
            'chunks' => $list,
        ];
    }

    public function onSend(callable $handler): void
    {
        $this->handler = $handler;
    }

    public function onStream(callable $handler): void
    {
        $this->streamHandler = $handler;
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

    public function stream(HttpRequest $request, callable $onChunk): HttpResponse
    {
        $this->requests[] = $request;
        if ($this->streamHandler !== null) {
            $result = ($this->streamHandler)($request, $onChunk);
            if ($result instanceof HttpResponse) {
                return $result;
            }
        }
        if ($this->streamQueue === []) {
            throw new RuntimeException('MockTransport: no queued stream for ' . $request->method . ' ' . $request->url);
        }
        $item = array_shift($this->streamQueue);
        if ($item['status'] >= 400) {
            return new HttpResponse($item['status'], $item['body'], $item['headers'], $request->url);
        }
        foreach ($item['chunks'] as $chunk) {
            $continue = $onChunk($chunk);
            if ($continue === false) {
                break;
            }
        }

        return new HttpResponse($item['status'], '', $item['headers'], $request->url);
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
