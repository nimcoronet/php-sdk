<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\AppleClientSecret;
use Coronet\Client;

/**
 * Service handling the Settings admin API (`/api/settings`).
 */
class SettingsService
{
    public function __construct(public Client $client)
    {
    }

    /**
     * Fetches all available app settings.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function getAll(array $options = []): array
    {
        $data = $this->client->send('/api/settings', [
            'method' => 'GET',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return is_array($data) ? $data : [];
    }

    /**
     * Bulk updates app settings (partial update semantics on the server).
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function update(array $body = [], array $options = []): array
    {
        $data = $this->client->send('/api/settings', [
            'method' => 'PATCH',
            'body' => $body,
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return is_array($data) ? $data : [];
    }

    /**
     * Performs an S3 filesystem connection test.
     *
     * @param string $filesystem "storage" or "backups"
     * @param array<string, mixed> $options
     */
    public function testS3(string $filesystem = 'storage', array $options = []): bool
    {
        $this->client->send('/api/settings/test/s3', [
            'method' => 'POST',
            'body' => ['filesystem' => $filesystem],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * Sends a test email.
     *
     * @param string $collectionIdOrName auth collection id or name
     * @param string $emailTemplate one of verification, password-reset, email-change, otp, login-alert
     * @param array<string, mixed> $options
     */
    public function testEmail(
        string $collectionIdOrName,
        string $toEmail,
        string $emailTemplate,
        array $options = [],
    ): bool {
        $this->client->send('/api/settings/test/email', [
            'method' => 'POST',
            'body' => [
                'collection' => $collectionIdOrName,
                'email' => $toEmail,
                'template' => $emailTemplate,
            ],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * Generates a new Apple OAuth2 client secret.
     *
     * @param array<string, mixed> $options
     */
    public function generateAppleClientSecret(
        string $clientId,
        string $teamId,
        string $keyId,
        string $privateKey,
        int $duration,
        array $options = [],
    ): AppleClientSecret {
        $data = $this->client->send('/api/settings/apple/generate-client-secret', [
            'method' => 'POST',
            'body' => [
                'clientId' => $clientId,
                'teamId' => $teamId,
                'keyId' => $keyId,
                'privateKey' => $privateKey,
                'duration' => $duration,
            ],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return new AppleClientSecret(is_array($data) ? $data : []);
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
