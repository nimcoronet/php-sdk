<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Client;
use Coronet\HealthCheck;

/**
 * Service handling the Health API (`/api/health`).
 */
class HealthService
{
    public function __construct(public Client $client)
    {
    }

    /**
     * Checks the health status of the API.
     *
     * @param array<string, mixed> $options
     */
    public function check(array $options = []): HealthCheck
    {
        $data = $this->client->send('/api/health', [
            'method' => 'GET',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return new HealthCheck(is_array($data) ? $data : []);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function buildQuery(array $options): array
    {
        /** @var array<string, mixed> $query */
        $query = isset($options['query']) && is_array($options['query']) ? $options['query'] : [];
        foreach (['expand', 'fields', 'filter', 'sort'] as $key) {
            if (isset($options[$key]) && is_string($options[$key])) {
                $query[$key] = $options[$key];
            }
        }
        if (isset($options['skipTotal']) && is_bool($options['skipTotal'])) {
            $query['skipTotal'] = $options['skipTotal'] ? 1 : 0;
        }

        return $query;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    private function extractHeaders(array $options): array
    {
        $headers = [];
        if (isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                if (is_string($name) && (is_string($value) || is_int($value) || is_float($value) || is_bool($value))) {
                    $headers[$name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                }
            }
        }

        return $headers;
    }
}
