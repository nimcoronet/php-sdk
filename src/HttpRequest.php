<?php

declare(strict_types=1);

namespace Coronet;

final class HttpRequest
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers = [],
        public ?string $body = null,
        public float $timeout = 30.0,
    ) {
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = [];
        foreach ($this->headers as $key => $existing) {
            if (strcasecmp($key, $name) !== 0) {
                $headers[$key] = $existing;
            }
        }
        $headers[$name] = $value;

        return new self($this->method, $this->url, $headers, $this->body, $this->timeout);
    }

    /**
     * @return array<string, list<string>>
     */
    public function queryParams(): array
    {
        $query = parse_url($this->url, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return [];
        }
        $result = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            $value = urldecode($parts[1] ?? '');
            $result[$name] = [...($result[$name] ?? []), $value];
        }

        return $result;
    }

    public function queryParam(string $name): ?string
    {
        $params = $this->queryParams();
        if (!isset($params[$name]) || $params[$name] === []) {
            return null;
        }

        return $params[$name][count($params[$name]) - 1];
    }

    public function path(): string
    {
        $path = parse_url($this->url, PHP_URL_PATH);

        return is_string($path) ? $path : '';
    }

    public function json(): mixed
    {
        if ($this->body === null || $this->body === '') {
            return null;
        }
        $decoded = json_decode($this->body, true);

        return $decoded;
    }
}
