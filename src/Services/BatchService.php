<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Batch\BatchRequest;
use Coronet\Batch\BatchResult;
use Coronet\Batch\SubBatchService;
use Coronet\Client;

class BatchService
{
    /** @var list<BatchRequest> */
    private array $requests = [];

    /** @var array<string, SubBatchService> */
    private array $subs = [];

    public function __construct(public Client $client)
    {
    }

    public function collection(string $collectionIdOrName): SubBatchService
    {
        if (!isset($this->subs[$collectionIdOrName])) {
            $this->subs[$collectionIdOrName] = new SubBatchService($this, $collectionIdOrName);
        }

        return $this->subs[$collectionIdOrName];
    }

    /**
     * @internal
     */
    public function addRequest(BatchRequest $request): void
    {
        $this->requests[] = $request;
    }

    /**
     * Sends all queued sub-requests to /api/batch and returns the results in
     * request order.
     *
     * @param array<string, mixed> $options
     * @return list<BatchResult>
     */
    public function send(array $options = []): array
    {
        $requestPayloads = [];
        $files = [];

        foreach ($this->requests as $index => $request) {
            $requestPayloads[] = [
                'method' => $request->method,
                'url' => $request->url,
                'headers' => (object) $request->headers,
                'body' => (object) $request->body,
            ];
            foreach ($request->files as $fileEntry) {
                $key = 'requests.' . $index . '.' . $fileEntry['field'];
                $files[$key][] = $fileEntry['value'];
            }
        }

        $send = $options;
        $send['method'] = 'POST';
        $send['body'] = ['requests' => $requestPayloads];
        if ($files !== []) {
            $send['files'] = $files;
        } else {
            unset($send['files']);
        }

        $data = $this->client->send('/api/batch', $send);
        if (!is_array($data) || !array_is_list($data)) {
            return [];
        }

        $results = [];
        foreach ($data as $item) {
            $results[] = BatchResult::fromArray($item);
        }

        return $results;
    }
}
