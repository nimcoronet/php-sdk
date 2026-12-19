<?php

declare(strict_types=1);

namespace Coronet\Batch;

use Coronet\Multipart;
use Coronet\Services\BatchService;
use Coronet\Util;

/**
 * Builder for record requests targeting a single collection within a
 * BatchService.
 */
class SubBatchService
{
    private const KNOWN_OPTIONS = [
        'query',
        'params',
        'headers',
        'files',
        'expand',
        'fields',
        'filter',
        'sort',
        'skipTotal',
        'timeout',
        'body',
        'method',
    ];

    public function __construct(
        private BatchService $batch,
        public string $collectionIdOrName,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     */
    public function upsert(array $body = [], array $options = []): void
    {
        $this->add('PUT', $this->recordUrl($options, null), $body, $options);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     */
    public function create(array $body = [], array $options = []): void
    {
        $this->add('POST', $this->recordUrl($options, null), $body, $options);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     */
    public function update(string $id, array $body = [], array $options = []): void
    {
        $this->add('PATCH', $this->recordUrl($options, $id), $body, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function delete(string $id, array $options = []): void
    {
        $this->add('DELETE', $this->recordUrl($options, $id), [], $options);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     */
    private function add(string $method, string $url, array $body, array $options): void
    {
        [$cleanBody, $files] = $this->prepareBodyAndFiles($body, $options);
        $this->batch->addRequest(new BatchRequest(
            $method,
            $url,
            $this->extractHeaders($options),
            $cleanBody,
            $files,
        ));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function recordUrl(array $options, ?string $recordId): string
    {
        $path = '/api/collections/' . Util::encodeURIComponent($this->collectionIdOrName) . '/records';
        if ($recordId !== null) {
            $path .= '/' . Util::encodeURIComponent($recordId);
        }
        $query = $this->buildQuery($options);
        $qs = Util::serializeQueryParams($query);
        if ($qs !== '') {
            $path .= (str_contains($path, '?') ? '&' : '?') . $qs;
        }

        return $path;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function buildQuery(array $options): array
    {
        /** @var array<string, mixed> $query */
        $query = isset($options['query']) && is_array($options['query']) ? $options['query'] : [];
        if (isset($options['params']) && is_array($options['params'])) {
            /** @var array<string, mixed> $params */
            $params = $options['params'];
            $query = array_merge($params, $query);
        }
        foreach (['expand', 'fields', 'filter', 'sort'] as $key) {
            if (isset($options[$key]) && is_string($options[$key])) {
                $query[$key] = $options[$key];
            }
        }
        if (isset($options['skipTotal'])) {
            if (is_bool($options['skipTotal'])) {
                $query['skipTotal'] = $options['skipTotal'] ? 1 : 0;
            } elseif (is_int($options['skipTotal'])) {
                $query['skipTotal'] = $options['skipTotal'];
            }
        }
        foreach ($options as $key => $value) {
            if (is_string($key) && !in_array($key, self::KNOWN_OPTIONS, true)) {
                $query[$key] = $value;
            }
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

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     * @return array{0: array<string, mixed>, 1: list<array{field: string, value: mixed}>}
     */
    private function prepareBodyAndFiles(array $body, array $options): array
    {
        $cleanBody = [];
        $files = [];

        foreach ($body as $field => $value) {
            $fieldName = (string) $field;
            if (Multipart::isFile($value)) {
                $files[] = ['field' => $fieldName, 'value' => $value];
                continue;
            }
            if (is_array($value) && array_is_list($value)) {
                $fileItems = [];
                $nonFileItems = [];
                foreach ($value as $item) {
                    if (Multipart::isFile($item)) {
                        $fileItems[] = $item;
                    } else {
                        $nonFileItems[] = $item;
                    }
                }
                if ($fileItems !== [] && count($fileItems) === count($value)) {
                    foreach ($fileItems as $item) {
                        $files[] = ['field' => $fieldName, 'value' => $item];
                    }
                    continue;
                }
                if ($fileItems !== []) {
                    $cleanBody[$fieldName] = $nonFileItems;
                    $fileField = $fieldName;
                    if (!str_starts_with($fileField, '+') && !str_ends_with($fileField, '+')) {
                        $fileField .= '+';
                    }
                    foreach ($fileItems as $item) {
                        $files[] = ['field' => $fileField, 'value' => $item];
                    }
                    continue;
                }
                $cleanBody[$fieldName] = $value;
                continue;
            }
            $cleanBody[$fieldName] = $value;
        }

        if (isset($options['files']) && is_array($options['files'])) {
            foreach ($options['files'] as $field => $fileValue) {
                if (!is_string($field)) {
                    continue;
                }
                $entries = is_array($fileValue) && !Multipart::isFile($fileValue) ? $fileValue : [$fileValue];
                foreach ($entries as $entry) {
                    if (Multipart::isFile($entry)) {
                        $files[] = ['field' => $field, 'value' => $entry];
                    }
                }
            }
        }

        return [$cleanBody, $files];
    }
}
