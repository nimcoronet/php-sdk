<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Client;
use Coronet\Record;
use Coronet\Util;

class FileService
{
    public function __construct(public Client $client)
    {
    }

    /**
     * Builds an absolute URL for a record file.
     *
     * Supported options: thumb, download, token.
     *
     * @param array<string, mixed> $options
     */
    public function getURL(Record $record, string $filename, array $options = []): string
    {
        if ($filename === '' || $record->id === '') {
            return '';
        }
        $collectionIdOrName = $record->collectionId !== '' ? $record->collectionId : $record->collectionName;
        if ($collectionIdOrName === '') {
            return '';
        }

        $path = '/api/files/'
            . Util::encodeURIComponent($collectionIdOrName) . '/'
            . Util::encodeURIComponent($record->id) . '/'
            . Util::encodeURIComponent($filename);
        $url = $this->client->buildUrl($path);

        if (array_key_exists('download', $options) && $options['download'] === false) {
            unset($options['download']);
        }
        $qs = Util::serializeQueryParams($options);
        if ($qs !== '') {
            $url .= (str_contains($url, '?') ? '&' : '?') . $qs;
        }

        return $url;
    }

    /**
     * Requests a new short-lived file access token for the current auth state.
     *
     * @param array<string, mixed> $options
     */
    public function getToken(array $options = []): string
    {
        $send = $options;
        $send['method'] = 'POST';
        $data = $this->client->send('/api/files/token', $send);
        if (is_array($data) && isset($data['token']) && is_string($data['token'])) {
            return $data['token'];
        }

        return '';
    }
}
