<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\Collection;
use Coronet\Record;
use Coronet\ResultList;
use Coronet\Util;
use JsonSerializable;

/**
 * Service handling the Collections admin API (`/api/collections`).
 *
 * All endpoints require a superuser auth token; the server validates it.
 */
class CollectionService
{
    public function __construct(public Client $client)
    {
    }

    public function baseCrudPath(): string
    {
        return '/api/collections';
    }

    /**
     * @param array<string, mixed> $options
     */
    public function getList(int $page = 1, int $perPage = 30, array $options = []): ResultList
    {
        $query = $this->buildQuery($options);
        $query['page'] = $page;
        $query['perPage'] = $perPage;

        $data = $this->client->send($this->baseCrudPath(), [
            'method' => 'GET',
            'query' => $query,
            'headers' => $this->extractHeaders($options),
        ]);

        return $this->decodeResultList(is_array($data) ? $data : []);
    }

    /**
     * @param array<string, mixed> $options
     * @return list<Collection>
     */
    public function getFullList(array $options = [], int $batch = 1000): array
    {
        if (
            isset($options['batch'])
            && (is_int($options['batch']) || (is_string($options['batch']) && ctype_digit($options['batch'])))
        ) {
            $batch = (int) $options['batch'];
        }
        $pageSize = $batch > 0 ? $batch : 1000;
        $results = [];
        $page = 1;
        while (true) {
            $listOptions = $options;
            $listOptions['skipTotal'] = true;
            $list = $this->getList($page, $pageSize, $listOptions);
            foreach ($list->items as $item) {
                if ($item instanceof Collection) {
                    $results[] = $item;
                } else {
                    $results[] = new Collection($item->toArray());
                }
            }
            if (count($list->items) === 0 || count($list->items) < $pageSize) {
                break;
            }
            $page++;
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function getOne(string $id, array $options = []): Collection
    {
        if ($id === '') {
            throw new ClientResponseError(
                $this->client->buildUrl($this->baseCrudPath() . '/'),
                404,
                [
                    'code' => 404,
                    'message' => 'Missing required record id.',
                    'data' => [],
                ],
            );
        }

        $data = $this->client->send($this->baseCrudPath() . '/' . Util::encodeURIComponent($id), [
            'method' => 'GET',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return new Collection(is_array($data) ? $data : []);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     */
    public function create(array $body = [], array $options = []): Collection
    {
        $data = $this->client->send($this->baseCrudPath(), [
            'method' => 'POST',
            'body' => $body,
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return new Collection(is_array($data) ? $data : []);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     */
    public function update(string $id, array $body = [], array $options = []): Collection
    {
        $data = $this->client->send($this->baseCrudPath() . '/' . Util::encodeURIComponent($id), [
            'method' => 'PATCH',
            'body' => $body,
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return new Collection(is_array($data) ? $data : []);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function delete(string $id, array $options = []): bool
    {
        $this->client->send($this->baseCrudPath() . '/' . Util::encodeURIComponent($id), [
            'method' => 'DELETE',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * Deletes all records associated with the specified collection.
     *
     * @param array<string, mixed> $options
     */
    public function truncate(string $collectionIdOrName, array $options = []): bool
    {
        $this->client->send(
            $this->baseCrudPath() . '/' . Util::encodeURIComponent($collectionIdOrName) . '/truncate',
            [
                'method' => 'DELETE',
                'query' => $this->buildQuery($options),
                'headers' => $this->extractHeaders($options),
            ],
        );

        return true;
    }

    /**
     * Imports the provided collections configuration.
     *
     * Each element may be a Collection, Record, JsonSerializable or array.
     * When `$deleteMissing` is true, local non-system collections not present
     * in the imported configuration are deleted.
     *
     * @param array<mixed, mixed> $collections
     * @param array<string, mixed> $options
     */
    public function import(array $collections, bool $deleteMissing = false, array $options = []): bool
    {
        $serialized = [];
        foreach ($collections as $item) {
            if ($item instanceof Collection || $item instanceof Record) {
                $serialized[] = $item->toArray();
            } elseif ($item instanceof JsonSerializable) {
                $value = $item->jsonSerialize();
                $serialized[] = is_array($value) ? $value : Util::normalizeJsonValue($value);
            } elseif (is_array($item)) {
                $serialized[] = $item;
            } else {
                $serialized[] = Util::normalizeJsonValue($item);
            }
        }

        $this->client->send($this->baseCrudPath() . '/import', [
            'method' => 'PUT',
            'body' => [
                'collections' => $serialized,
                'deleteMissing' => $deleteMissing,
            ],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * Returns scaffolds keyed by collection type (`base`, `auth`, `view`).
     *
     * @param array<string, mixed> $options
     * @return array<string, Collection>
     */
    public function getScaffolds(array $options = []): array
    {
        $data = $this->client->send($this->baseCrudPath() . '/meta/scaffolds', [
            'method' => 'GET',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        $result = [];
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $result[(string) $key] = new Collection($value);
                }
            }
        }

        return $result;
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
                if ($item instanceof Collection) {
                    $items[] = $item;
                } elseif (is_array($item)) {
                    $items[] = new Collection($item);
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
