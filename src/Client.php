<?php

declare(strict_types=1);

namespace Coronet;

use Coronet\Services\BackupService;
use Coronet\Services\BatchService;
use Coronet\Services\CollectionService;
use Coronet\Services\CronService;
use Coronet\Services\FileService;
use Coronet\Services\HealthService;
use Coronet\Services\LogService;
use Coronet\Services\RealtimeService;
use Coronet\Services\RecordService;
use Coronet\Services\SettingsService;
use Coronet\Services\SqlService;
use JsonException;
use Throwable;

class Client
{
    public string $baseURL;

    public AuthStore $authStore;

    public string $lang;

    public HttpTransport $transport;

    public int|float $timeout;

    /** @var callable(string, array<string, mixed>): mixed|null */
    public $beforeSend = null;

    /** @var callable(HttpResponse, mixed, array<string, mixed>): mixed|null */
    public $afterSend = null;

    public CollectionService $collections;

    public FileService $files;

    public LogService $logs;

    public RealtimeService $realtime;

    public HealthService $health;

    public BackupService $backups;

    public CronService $crons;

    public SettingsService $settings;

    public SqlService $sql;

    /** @var array<string, RecordService> */
    private array $recordServices = [];

    public function __construct(
        string $baseURL = '/',
        ?AuthStore $authStore = null,
        string $lang = 'en-US',
        ?HttpTransport $transport = null,
        int|float $timeout = 30,
    ) {
        $this->baseURL = $baseURL;
        $this->authStore = $authStore ?? new MemoryAuthStore();
        $this->lang = $lang;
        $this->transport = $transport ?? new CurlTransport();
        $this->timeout = $timeout;

        $this->collections = new CollectionService($this);
        $this->files = new FileService($this);
        $this->logs = new LogService($this);
        $this->realtime = new RealtimeService($this);
        $this->health = new HealthService($this);
        $this->backups = new BackupService($this);
        $this->crons = new CronService($this);
        $this->settings = new SettingsService($this);
        $this->sql = new SqlService($this);
    }

    public function collection(string $idOrName): RecordService
    {
        if (!isset($this->recordServices[$idOrName])) {
            $this->recordServices[$idOrName] = new RecordService($this, $idOrName);
        }

        return $this->recordServices[$idOrName];
    }

    public function admins(): RecordService
    {
        return $this->collection('_superusers');
    }

    public function createBatch(): BatchService
    {
        return new BatchService($this);
    }

    /**
     * Coronet extension: anonymous sign-in for the given auth collection
     * (defaults to "users").
     *
     * @param array<string, mixed> $options
     */
    public function authAnonymous(string $collection = 'users', array $options = []): RecordAuthResponse
    {
        return $this->collection($collection)->authAnonymous($options);
    }

    /**
     * Coronet extension: upgrades the anonymous session to email/password.
     *
     * @param array<string, mixed> $options
     */
    public function upgradeAnonymous(
        string $email,
        string $password,
        string $passwordConfirm,
        string $collection = 'users',
        array $options = [],
    ): RecordAuthResponse {
        return $this->collection($collection)->upgradeAnonymous($email, $password, $passwordConfirm, $options);
    }

    /**
     * Builds a full URL by safely concatenating the path to the base URL.
     *
     * @param array<string, mixed> $query
     */
    public function buildUrl(string $path, array $query = []): string
    {
        $base = $this->baseURL;
        if ($path === '') {
            $url = $base;
        } else {
            if (!str_ends_with($base, '/')) {
                $base .= '/';
            }
            $url = $base . (str_starts_with($path, '/') ? substr($path, 1) : $path);
        }
        $qs = Util::serializeQueryParams($query);
        if ($qs !== '') {
            $url .= (str_contains($url, '?') ? '&' : '?') . $qs;
        }

        return $url;
    }

    /**
     * Constructs a filter expression with {:param} placeholders populated
     * using the JS SDK's escaping rules.
     *
     * @param array<string, mixed> $params
     */
    public function filter(string $raw, array $params = []): string
    {
        if ($params === []) {
            return $raw;
        }
        $result = $raw;
        foreach ($params as $key => $value) {
            if (is_bool($value)) {
                $replacement = $value ? 'true' : 'false';
            } elseif (is_int($value) || is_float($value)) {
                $replacement = Util::numberToString($value);
            } elseif (is_string($value)) {
                $replacement = "'" . str_replace("'", "\\'", $value) . "'";
            } elseif ($value === null) {
                $replacement = 'null';
            } elseif ($value instanceof \DateTimeInterface) {
                $replacement = "'" . Util::formatDateQuery($value) . "'";
            } else {
                $json = Util::jsonEncode($value);
                $replacement = "'" . str_replace("'", "\\'", $json) . "'";
            }
            $result = str_replace('{:' . (string) $key . '}', $replacement, $result);
        }

        return $result;
    }

    /**
     * Sends an API HTTP request and returns the parsed response data.
     *
     * @param array<string, mixed> $options
     * @throws ClientResponseError
     */
    public function send(string $path, array $options = []): mixed
    {
        $url = $this->buildUrl($path);
        $state = $this->normalizeSendOptions($options);

        $before = $this->beforeSend;
        if ($before !== null && is_callable($before)) {
            $result = $before($url, $state);
            if (is_array($result)) {
                if (array_key_exists('url', $result) || array_key_exists('options', $result)) {
                    if (isset($result['url']) && is_string($result['url'])) {
                        $url = $result['url'];
                    }
                    if (isset($result['options']) && is_array($result['options'])) {
                        $state = $this->normalizeSendOptions($result['options']);
                    }
                } elseif ($result !== []) {
                    $state = $this->normalizeSendOptions($result);
                }
            }
        }

        $qs = Util::serializeQueryParams($state['query']);
        if ($qs !== '') {
            $url .= (str_contains($url, '?') ? '&' : '?') . $qs;
        }

        $headers = $state['headers'];
        $hasHeader = static function (array $headers, string $name): bool {
            foreach (array_keys($headers) as $key) {
                if (strcasecmp((string) $key, $name) === 0) {
                    return true;
                }
            }

            return false;
        };
        $setHeader = static function (array $headers, string $name, string $value): array {
            foreach (array_keys($headers) as $key) {
                if (strcasecmp((string) $key, $name) === 0) {
                    unset($headers[$key]);
                }
            }
            $headers[$name] = $value;

            return $headers;
        };

        if (!$hasHeader($headers, 'Accept-Language')) {
            $headers = $setHeader($headers, 'Accept-Language', $this->lang);
        }
        if ($this->authStore->token() !== '' && !$hasHeader($headers, 'Authorization')) {
            $headers = $setHeader($headers, 'Authorization', $this->authStore->token());
        }

        $body = $state['body'];
        $files = $state['files'];
        $isMultipart = $files !== [] || Multipart::hasFiles($body);
        $requestBody = null;

        if ($isMultipart) {
            if ($body === null) {
                $bodyArray = [];
            } elseif (is_array($body)) {
                $bodyArray = $body;
            } else {
                throw new ClientResponseError($url, 0, [], false, new \InvalidArgumentException('Multipart body must be an array.'));
            }
            try {
                $payload = Multipart::prepare($bodyArray, $files);
            } catch (JsonException $e) {
                throw new ClientResponseError($url, 0, [], false, $e);
            }
            $headers = $setHeader($headers, 'Content-Type', $payload['contentType']);
            $requestBody = $payload['body'];
        } else {
            if (!$hasHeader($headers, 'Content-Type')) {
                $headers = $setHeader($headers, 'Content-Type', 'application/json');
            }
            if ($body !== null) {
                if (is_string($body)) {
                    $requestBody = $body;
                } else {
                    try {
                        $requestBody = Util::jsonEncode($body, $body === []);
                    } catch (JsonException $e) {
                        throw new ClientResponseError($url, 0, [], false, $e);
                    }
                }
            }
        }

        $timeout = $state['timeout'] ?? $this->timeout;
        $request = new HttpRequest($state['method'], $url, $headers, $requestBody, (float) $timeout);

        try {
            $response = $this->transport->send($request);
        } catch (ClientResponseError $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ClientResponseError($url, 0, [], false, $e);
        }

        $data = $this->parseResponseBody($response->body);

        $after = $this->afterSend;
        if ($after !== null && is_callable($after)) {
            $result = $after($response, $data, $state);
            if ($result !== null) {
                $data = $result;
            }
        }

        if ($response->status >= 400) {
            $errorResponse = is_array($data)
                ? $data
                : (is_string($data) && $data !== '' ? ['message' => $data] : []);
            throw new ClientResponseError(
                $response->url !== '' ? $response->url : $url,
                $response->status,
                $errorResponse,
            );
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{method: string, body: mixed, query: array<string, mixed>, headers: array<string, string>, files: array<mixed, mixed>, timeout: ?float}
     */
    private function normalizeSendOptions(array $options): array
    {
        $known = ['method', 'body', 'query', 'params', 'headers', 'files', 'timeout'];
        $query = [];
        $headers = [];
        $files = [];
        $method = 'GET';
        $body = null;
        $timeout = null;

        if (isset($options['query']) && is_array($options['query'])) {
            /** @var array<string, mixed> $queryInput */
            $queryInput = $options['query'];
            $query = $queryInput;
        }
        if (isset($options['params']) && is_array($options['params'])) {
            /** @var array<string, mixed> $paramsInput */
            $paramsInput = $options['params'];
            $query = array_merge($paramsInput, $query);
        }
        if (isset($options['method']) && is_string($options['method'])) {
            $method = strtoupper($options['method']);
        }
        if (array_key_exists('body', $options)) {
            $body = $options['body'];
        }
        if (isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                if (is_string($name) && (is_string($value) || is_int($value) || is_float($value) || is_bool($value))) {
                    $headers[$name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                }
            }
        }
        if (isset($options['files']) && is_array($options['files'])) {
            /** @var array<mixed, mixed> $filesInput */
            $filesInput = $options['files'];
            $files = $filesInput;
        }
        if (isset($options['timeout']) && (is_int($options['timeout']) || is_float($options['timeout']))) {
            $timeout = (float) $options['timeout'];
        }
        foreach ($options as $key => $value) {
            if (is_string($key) && !in_array($key, $known, true)) {
                $query[$key] = $value;
            }
        }

        return [
            'method' => $method,
            'body' => $body,
            'query' => $query,
            'headers' => $headers,
            'files' => $files,
            'timeout' => $timeout,
        ];
    }

    private function parseResponseBody(string $body): mixed
    {
        if (trim($body) === '') {
            return [];
        }
        try {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $body;
        }
    }
}
