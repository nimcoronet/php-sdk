<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Client;
use Coronet\CronJob;
use Coronet\Util;

/**
 * Service handling the Crons admin API (`/api/crons`).
 */
class CronService
{
    public function __construct(public Client $client)
    {
    }

    /**
     * Returns all registered cron jobs.
     *
     * @param array<string, mixed> $options
     * @return list<CronJob>
     */
    public function getFullList(array $options = []): array
    {
        $data = $this->client->send('/api/crons', [
            'method' => 'GET',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        $jobs = [];
        if (is_array($data)) {
            foreach ($data as $item) {
                if ($item instanceof CronJob) {
                    $jobs[] = $item;
                } elseif (is_array($item)) {
                    $jobs[] = new CronJob($item);
                }
            }
        }

        return $jobs;
    }

    /**
     * Runs the specified cron job.
     *
     * @param array<string, mixed> $options
     */
    public function run(string $jobId, array $options = []): bool
    {
        $this->client->send('/api/crons/' . Util::encodeURIComponent($jobId), [
            'method' => 'POST',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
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
