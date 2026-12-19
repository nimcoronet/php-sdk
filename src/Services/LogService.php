<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\HourlyStats;
use Coronet\LogEntry;
use Coronet\ResultList;
use Coronet\Util;

/**
 * Service handling the Logs admin API (`/api/logs`).
 */
class LogService
{
    public function __construct(public Client $client)
    {
    }

    /**
     * Returns a paginated logs list.
     *
     * @param array<string, mixed> $options
     */
    public function getList(int $page = 1, int $perPage = 30, array $options = []): ResultList
    {
        $query = $this->buildQuery($options);
        $query['page'] = $page;
        $query['perPage'] = $perPage;

        $data = $this->client->send('/api/logs', [
            'method' => 'GET',
            'query' => $query,
            'headers' => $this->extractHeaders($options),
        ]);

        return $this->decodeResultList(is_array($data) ? $data : []);
    }

    /**
     * Returns a single log by its id.
     *
     * @param array<string, mixed> $options
     */
    public function getOne(string $id, array $options = []): LogEntry
    {
        if ($id === '') {
            throw new ClientResponseError(
                $this->client->buildUrl('/api/logs/'),
                404,
                [
                    'code' => 404,
                    'message' => 'Missing required log id.',
                    'data' => [],
                ],
            );
        }

        $data = $this->client->send('/api/logs/' . Util::encodeURIComponent($id), [
            'method' => 'GET',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return new LogEntry(is_array($data) ? $data : []);
    }

    /**
     * Returns request logs statistics. The optional filter can be passed as
     * the first string argument or via `$options['filter']`.
     *
     * @param string|array<string, mixed> $filterOrOptions
     * @param array<string, mixed> $options
     * @return list<HourlyStats>
     */
    public function getStats(string|array $filterOrOptions = [], array $options = []): array
    {
        $filter = null;
        if (is_string($filterOrOptions)) {
            $filter = $filterOrOptions;
        } elseif ($options === []) {
            $options = $filterOrOptions;
        }
        $query = $this->buildQuery($options);
        if ($filter !== null) {
            $query['filter'] = $filter;
        }

        $data = $this->client->send('/api/logs/stats', [
            'method' => 'GET',
            'query' => $query,
            'headers' => $this->extractHeaders($options),
        ]);

        $stats = [];
        if (is_array($data)) {
            foreach ($data as $item) {
                if ($item instanceof HourlyStats) {
                    $stats[] = $item;
                } elseif (is_array($item)) {
                    $stats[] = new HourlyStats($item);
                }
            }
        }

        return $stats;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function decodeResultList(array $data): ResultList
    {
        $page = isset($data['page']) && is_numeric($data['page']) ? (int) $data['page'] : 0;
        $perPage = isset($data['perPage']) && is_numeric($data['perPage']) ? (int) $data['perPage'] : 0;
        $totalItems = isset($data['totalItems']) && is_numeric($data['totalItems']) ? (int) $data['totalItems'] : 0;
        $totalPages = isset($data['totalPages']) && is_numeric($data['totalPages']) ? (int) $data['totalPages'] : 0;
        $items = [];
        if (isset($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $item) {
                if ($item instanceof LogEntry) {
                    $items[] = $item;
                } elseif (is_array($item)) {
                    $items[] = new LogEntry($item);
                }
            }
        }

        return new ResultList($page, $perPage, $totalItems, $totalPages, $items);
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
