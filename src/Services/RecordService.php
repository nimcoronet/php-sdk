<?php

declare(strict_types=1);

namespace Coronet\Services;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\Jwt;
use Coronet\MemoryAuthStore;
use Coronet\Record;
use Coronet\RecordAuthResponse;
use Coronet\ResultList;
use Coronet\Util;
use InvalidArgumentException;

class RecordService
{
    public function __construct(
        public Client $client,
        public string $collectionIdOrName,
    ) {
    }

    public function baseCollectionPath(): string
    {
        return '/api/collections/' . Util::encodeURIComponent($this->collectionIdOrName);
    }

    public function baseCrudPath(): string
    {
        return $this->baseCollectionPath() . '/records';
    }

    public function isSuperusers(): bool
    {
        return $this->collectionIdOrName === '_superusers' || $this->collectionIdOrName === '_pbc_2773867675';
    }

    // ------------------------------------------------------------------
    // Realtime delegation

    /**
     * @param array<string, mixed> $options
     * @return callable(): void
     */
    public function subscribe(string $topic, callable $callback, array $options = []): callable
    {
        if ($topic === '') {
            throw new InvalidArgumentException('Missing topic.');
        }

        return $this->client->realtime->subscribe($this->collectionIdOrName . '/' . $topic, $callback, $options);
    }

    public function unsubscribe(?string $topic = null): void
    {
        if ($topic !== null && $topic !== '') {
            $this->client->realtime->unsubscribe($this->collectionIdOrName . '/' . $topic);

            return;
        }
        $this->client->realtime->unsubscribeByPrefix($this->collectionIdOrName);
    }

    // ------------------------------------------------------------------
    // CRUD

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
     * @return list<Record>
     */
    public function getFullList(array $options = [], int $batch = 1000): array
    {
        if (isset($options['batch']) && (is_int($options['batch']) || (is_string($options['batch']) && ctype_digit($options['batch'])))) {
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
                $results[] = $item;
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
    public function getFirstListItem(string $filter, array $options = []): Record
    {
        $query = $this->buildQuery($options);
        $query['filter'] = $filter;
        $query['skipTotal'] = 1;
        $query['page'] = 1;
        $query['perPage'] = 1;

        $data = $this->client->send($this->baseCrudPath(), [
            'method' => 'GET',
            'query' => $query,
            'headers' => $this->extractHeaders($options),
        ]);
        $list = $this->decodeResultList(is_array($data) ? $data : []);
        if ($list->items === []) {
            throw new ClientResponseError(
                $this->client->buildUrl($this->baseCrudPath()),
                404,
                [
                    'code' => 404,
                    'message' => "The requested resource wasn't found.",
                    'data' => [],
                ],
            );
        }

        return $list->items[0];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function getOne(string $id, array $options = []): Record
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

        return new Record(is_array($data) ? $data : []);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     */
    public function create(array $body = [], array $options = []): Record
    {
        $send = [
            'method' => 'POST',
            'body' => $body,
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ];
        if (isset($options['files']) && is_array($options['files'])) {
            $send['files'] = $options['files'];
        }
        $data = $this->client->send($this->baseCrudPath(), $send);

        return new Record(is_array($data) ? $data : []);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options
     */
    public function update(string $id, array $body = [], array $options = []): Record
    {
        $send = [
            'method' => 'PATCH',
            'body' => $body,
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ];
        if (isset($options['files']) && is_array($options['files'])) {
            $send['files'] = $options['files'];
        }
        $data = $this->client->send($this->baseCrudPath() . '/' . Util::encodeURIComponent($id), $send);
        $updated = new Record(is_array($data) ? $data : []);

        $stored = $this->client->authStore->record();
        if (
            $stored !== null
            && $stored->id === $updated->id
            && (
                $stored->collectionId === $this->collectionIdOrName
                || $stored->collectionName === $this->collectionIdOrName
            )
        ) {
            $oldData = $stored->toArray();
            $newData = $updated->toArray();
            $merged = array_merge($oldData, $newData);
            $oldExpand = isset($oldData['expand']) && is_array($oldData['expand']) ? $oldData['expand'] : null;
            $newExpand = isset($newData['expand']) && is_array($newData['expand']) ? $newData['expand'] : null;
            if ($oldExpand !== null || $newExpand !== null) {
                $merged['expand'] = array_merge($oldExpand ?? [], $newExpand ?? []);
            }
            $this->client->authStore->save($this->client->authStore->token(), new Record($merged));
        }

        return $updated;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function delete(string $id, array $options = []): bool
    {
        $send = [
            'method' => 'DELETE',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ];
        $this->client->send($this->baseCrudPath() . '/' . Util::encodeURIComponent($id), $send);

        $stored = $this->client->authStore->record();
        if (
            $stored !== null
            && $stored->id === $id
            && (
                $stored->collectionId === $this->collectionIdOrName
                || $stored->collectionName === $this->collectionIdOrName
            )
        ) {
            $this->client->authStore->clear();
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Auth

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function listAuthMethods(array $options = []): array
    {
        $query = $this->buildQuery($options);
        if (!array_key_exists('fields', $query)) {
            $query['fields'] = 'mfa,otp,password,oauth2';
        }
        $data = $this->client->send($this->baseCollectionPath() . '/auth-methods', [
            'method' => 'GET',
            'query' => $query,
            'headers' => $this->extractHeaders($options),
        ]);

        /** @var array<string, mixed> */
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function authWithPassword(string $identity, string $password, array $options = []): RecordAuthResponse
    {
        $data = $this->client->send($this->baseCollectionPath() . '/auth-with-password', [
            'method' => 'POST',
            'body' => [
                'identity' => $identity,
                'password' => $password,
            ],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return $this->authResponse($data);
    }

    /**
     * @param array<string, mixed> $createData
     * @param array<string, mixed> $options
     */
    public function authWithOAuth2Code(
        string $provider,
        string $code,
        string $codeVerifier,
        string $redirectUrl,
        array $createData = [],
        array $options = [],
    ): RecordAuthResponse {
        $data = $this->client->send($this->baseCollectionPath() . '/auth-with-oauth2', [
            'method' => 'POST',
            'body' => [
                'provider' => $provider,
                'code' => $code,
                'codeVerifier' => $codeVerifier,
                'redirectURL' => $redirectUrl,
                'createData' => $createData === [] ? new \stdClass() : $createData,
            ],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return $this->authResponse($data);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function authRefresh(array $options = []): RecordAuthResponse
    {
        $data = $this->client->send($this->baseCollectionPath() . '/auth-refresh', [
            'method' => 'POST',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return $this->authResponse($data);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function requestPasswordReset(string $email, array $options = []): bool
    {
        $this->client->send($this->baseCollectionPath() . '/request-password-reset', [
            'method' => 'POST',
            'body' => ['email' => $email],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function confirmPasswordReset(
        string $passwordResetToken,
        string $password,
        string $passwordConfirm,
        array $options = [],
    ): bool {
        $this->client->send($this->baseCollectionPath() . '/confirm-password-reset', [
            'method' => 'POST',
            'body' => [
                'token' => $passwordResetToken,
                'password' => $password,
                'passwordConfirm' => $passwordConfirm,
            ],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function requestVerification(string $email, array $options = []): bool
    {
        $this->client->send($this->baseCollectionPath() . '/request-verification', [
            'method' => 'POST',
            'body' => ['email' => $email],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function confirmVerification(string $verificationToken, array $options = []): bool
    {
        $this->client->send($this->baseCollectionPath() . '/confirm-verification', [
            'method' => 'POST',
            'body' => ['token' => $verificationToken],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        $payload = Jwt::getTokenPayload($verificationToken);
        $stored = $this->client->authStore->record();
        if (
            $stored !== null
            && !$stored->get('verified', false)
            && isset($payload['id'], $payload['collectionId'])
            && is_string($payload['id'])
            && is_string($payload['collectionId'])
            && $stored->id === $payload['id']
            && $stored->collectionId === $payload['collectionId']
        ) {
            $updatedData = $stored->toArray();
            $updatedData['verified'] = true;
            $this->client->authStore->save(
                $this->client->authStore->token(),
                new Record($updatedData),
            );
        }

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function requestEmailChange(string $newEmail, array $options = []): bool
    {
        $this->client->send($this->baseCollectionPath() . '/request-email-change', [
            'method' => 'POST',
            'body' => ['newEmail' => $newEmail],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function confirmEmailChange(string $emailChangeToken, string $password, array $options = []): bool
    {
        $this->client->send($this->baseCollectionPath() . '/confirm-email-change', [
            'method' => 'POST',
            'body' => [
                'token' => $emailChangeToken,
                'password' => $password,
            ],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        $payload = Jwt::getTokenPayload($emailChangeToken);
        $stored = $this->client->authStore->record();
        if (
            $stored !== null
            && isset($payload['id'], $payload['collectionId'])
            && is_string($payload['id'])
            && is_string($payload['collectionId'])
            && $stored->id === $payload['id']
            && $stored->collectionId === $payload['collectionId']
        ) {
            $this->client->authStore->clear();
        }

        return true;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function requestOTP(string $email, array $options = []): array
    {
        $data = $this->client->send($this->baseCollectionPath() . '/request-otp', [
            'method' => 'POST',
            'body' => ['email' => $email],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        /** @var array<string, mixed> */
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function authWithOTP(string $otpId, string $password, array $options = []): RecordAuthResponse
    {
        $data = $this->client->send($this->baseCollectionPath() . '/auth-with-otp', [
            'method' => 'POST',
            'body' => [
                'otpId' => $otpId,
                'password' => $password,
            ],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return $this->authResponse($data);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function impersonate(string $recordId, int $duration = 0, array $options = []): Client
    {
        $headers = $this->extractHeaders($options);
        $hasAuthorization = false;
        foreach (array_keys($headers) as $name) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $hasAuthorization = true;
                break;
            }
        }
        if (!$hasAuthorization) {
            $headers['Authorization'] = $this->client->authStore->token();
        }

        $tempClient = new Client(
            $this->client->baseURL,
            new MemoryAuthStore(),
            $this->client->lang,
            $this->client->transport,
            $this->client->timeout,
        );
        $data = $tempClient->send(
            $this->baseCollectionPath() . '/impersonate/' . Util::encodeURIComponent($recordId),
            [
                'method' => 'POST',
                'body' => ['duration' => $duration],
                'query' => $this->buildQuery($options),
                'headers' => $headers,
            ],
        );
        $response = $this->decodeAuthResponse($data);
        $tempClient->authStore->save($response->token, $response->record);

        return $tempClient;
    }

    /**
     * Coronet extension: anonymous sign-in for this auth collection.
     *
     * @param array<string, mixed> $options
     */
    public function authAnonymous(array $options = []): RecordAuthResponse
    {
        $data = $this->client->send($this->baseCollectionPath() . '/auth-anonymous', [
            'method' => 'POST',
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return $this->authResponse($data);
    }

    /**
     * Coronet extension: upgrades an anonymous record to email/password.
     *
     * @param array<string, mixed> $options
     */
    public function upgradeAnonymous(
        string $email,
        string $password,
        string $passwordConfirm,
        array $options = [],
    ): RecordAuthResponse {
        $data = $this->client->send($this->baseCollectionPath() . '/upgrade-anonymous', [
            'method' => 'POST',
            'body' => [
                'email' => $email,
                'password' => $password,
                'passwordConfirm' => $passwordConfirm,
            ],
            'query' => $this->buildQuery($options),
            'headers' => $this->extractHeaders($options),
        ]);

        return $this->authResponse($data);
    }

    // ------------------------------------------------------------------
    // Helpers

    private function authResponse(mixed $data): RecordAuthResponse
    {
        $response = $this->decodeAuthResponse($data);
        $this->client->authStore->save($response->token, $response->record);

        return $response;
    }

    private function decodeAuthResponse(mixed $data): RecordAuthResponse
    {
        $array = is_array($data) ? $data : [];
        $token = isset($array['token']) && is_string($array['token']) ? $array['token'] : '';
        $recordData = isset($array['record']) && is_array($array['record']) ? $array['record'] : [];
        $meta = isset($array['meta']) && is_array($array['meta']) ? $array['meta'] : null;

        return new RecordAuthResponse($token, new Record($recordData), $meta);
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
                if ($item instanceof Record) {
                    $items[] = $item;
                } elseif (is_array($item)) {
                    $items[] = new Record($item);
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
