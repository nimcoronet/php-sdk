<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\BackupFileInfo;
use Coronet\Client;
use Coronet\FileUpload;
use Coronet\Util;
use CURLFile;

/**
 * Service handling the Backups admin API (`/api/backups`).
 */
class BackupService
{
    public function __construct(public Client $client)
    {
    }

    /**
     * Returns all available backup files.
     *
     * @param array<string, mixed> $options
     * @return list<BackupFileInfo>
     */
    public function getFullList(array $options = []): array
    {
        $data = $this->client->send('/api/backups', [
            'method' => 'GET',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        $backups = [];
        if (is_array($data)) {
            foreach ($data as $item) {
                if ($item instanceof BackupFileInfo) {
                    $backups[] = $item;
                } elseif (is_array($item)) {
                    $backups[] = new BackupFileInfo($item);
                }
            }
        }

        return $backups;
    }

    /**
     * Initializes a new backup with the given basename (e.g. `my_backup.zip`).
     *
     * @param array<string, mixed> $options
     */
    public function create(string $basename = '', array $options = []): bool
    {
        $this->client->send('/api/backups', [
            'method' => 'POST',
            'body' => ['name' => $basename],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * Uploads an existing backup file (multipart field name must be `file`).
     *
     * Accepts a single FileUpload/CURLFile/path, or Kotlin-style
     * `upload($body, $files, $options)` arrays.
     *
     * @param FileUpload|CURLFile|string|array<mixed, mixed> $fileOrBody
     * @param array<mixed, mixed> $filesOrOptions
     * @param array<string, mixed> $options
     */
    public function upload(
        FileUpload|CURLFile|string|array $fileOrBody = [],
        array $filesOrOptions = [],
        array $options = [],
    ): bool {
        if ($fileOrBody instanceof FileUpload || $fileOrBody instanceof CURLFile) {
            $body = ['file' => $fileOrBody];
            $files = [];
            $options = $filesOrOptions;
        } elseif (is_string($fileOrBody)) {
            $body = ['file' => new FileUpload($fileOrBody)];
            $files = [];
            $options = $filesOrOptions;
        } elseif (func_num_args() >= 3) {
            $body = $fileOrBody;
            $files = $filesOrOptions;
        } elseif ($filesOrOptions !== [] && $this->looksLikeOptions($filesOrOptions)) {
            $body = $this->normalizeUploadBody($fileOrBody);
            $files = [];
            $options = $filesOrOptions;
        } elseif ($filesOrOptions !== []) {
            $body = $this->normalizeUploadBody($fileOrBody);
            $files = $filesOrOptions;
        } else {
            $body = $this->normalizeUploadBody($fileOrBody);
            $files = [];
        }

        $send = [
            'method' => 'POST',
            'body' => $body,
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ];
        if ($files !== []) {
            $send['files'] = $files;
        }
        $this->client->send('/api/backups/upload', $send);

        return true;
    }

    /**
     * Deletes a single backup file.
     *
     * @param array<string, mixed> $options
     */
    public function delete(string $key, array $options = []): bool
    {
        $this->client->send('/api/backups/' . Util::encodeURIComponent($key), [
            'method' => 'DELETE',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * Initializes an app data restore from an existing backup.
     *
     * @param array<string, mixed> $options
     */
    public function restore(string $key, array $options = []): bool
    {
        $this->client->send('/api/backups/' . Util::encodeURIComponent($key) . '/restore', [
            'method' => 'POST',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * Builds a download URL for a single existing backup using a superuser
     * file token (obtainable via `$pb->files->getToken()`) and the backup key.
     *
     * @param array<string, mixed> $query
     */
    public function getDownloadURL(string $token, string $key, array $query = []): string
    {
        if (!array_key_exists('token', $query)) {
            $query['token'] = $token;
        }

        return $this->client->buildUrl('/api/backups/' . Util::encodeURIComponent($key), $query);
    }

    /**
     * @param array<mixed, mixed> $input
     * @return array<string, mixed>
     */
    private function normalizeUploadBody(array $input): array
    {
        if ($input === []) {
            return [];
        }
        if (array_is_list($input)) {
            $value = count($input) === 1 ? $input[0] : $input;
            /** @var array<string, mixed> $body */
            $body = ['file' => $value];

            return $body;
        }

        /** @var array<string, mixed> $body */
        $body = $input;

        return $body;
    }

    /**
     * @param array<mixed, mixed> $values
     */
    private function looksLikeOptions(array $values): bool
    {
        foreach (['query', 'expand', 'fields', 'filter', 'sort', 'headers'] as $key) {
            if (array_key_exists($key, $values)) {
                return true;
            }
        }

        return false;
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
