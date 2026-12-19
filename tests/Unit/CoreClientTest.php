<?php

declare(strict_types=1);

namespace Coronet\Tests\Unit;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\HttpResponse;
use Coronet\Tests\Support\MockTransport;
use Coronet\Tests\Support\TestJwt;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CoreClientTest extends TestCase
{
    private MockTransport $transport;

    private Client $client;

    protected function setUp(): void
    {
        $this->transport = new MockTransport();
        $this->client = new Client('http://example.com', transport: $this->transport);
    }

    public function testBuildUrlHandlesBaseUrlsPathPrefixesAndSlashes(): void
    {
        self::assertSame('http://example.com/api/health', (new Client('http://example.com'))->buildUrl('/api/health'));
        self::assertSame('http://example.com/api/health', (new Client('http://example.com/'))->buildUrl('/api/health'));
        self::assertSame('http://example.com/t/acme/api/health', (new Client('http://example.com/t/acme'))->buildUrl('/api/health'));
        self::assertSame('http://example.com/t/acme/api/health', (new Client('http://example.com/t/acme/'))->buildUrl('api/health'));
        self::assertSame('http://example.com/t/acme/', (new Client('http://example.com/t/acme/'))->buildUrl(''));
        self::assertSame('http://example.com/api/health', (new Client('http://example.com'))->buildURL('/api/health'));
    }

    public function testBuildUrlSerializesQueryParams(): void
    {
        $url = (new Client('http://example.com/t/acme'))->buildUrl('/api/items', [
            'page' => 2,
            'q' => 'hello world',
            'tag' => ['a', 'b'],
            'skip' => null,
            'ok' => true,
            'obj' => ['a' => 1],
        ]);
        self::assertSame(
            'http://example.com/t/acme/api/items?page=2&q=hello%20world&tag=a&tag=b&ok=true&obj=%7B%22a%22%3A1%7D',
            $url,
        );
    }

    public function testConstructorNamedArgumentsAndTimeout(): void
    {
        $client = new Client(
            baseURL: 'http://example.com',
            authStore: null,
            lang: 'de-DE',
            transport: $this->transport,
            timeout: 12,
        );
        $this->transport->enqueue(['ok' => true]);
        $client->send('/api/test');
        $request = $this->transport->lastRequest();
        self::assertSame(12.0, $request->timeout);
        self::assertSame('de-DE', $request->header('Accept-Language'));
    }

    public function testSendGetEncodesQueryAndDefaultHeaders(): void
    {
        $this->transport->enqueue(['ok' => true]);
        $result = $this->client->send('/api/test', [
            'query' => [
                'q' => 'hello world',
                'tag' => ['a', 'b'],
                'skip' => null,
                'flag' => false,
                'obj' => ['n' => 1],
                'date' => new DateTimeImmutable('@0'),
            ],
        ]);
        self::assertSame(['ok' => true], $result);
        $request = $this->transport->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/api/test', $request->path());
        self::assertSame('hello world', $request->queryParam('q'));
        self::assertSame(['a', 'b'], $request->queryParams()['tag']);
        self::assertNull($request->queryParam('skip'));
        self::assertSame('false', $request->queryParam('flag'));
        self::assertSame('{"n":1}', $request->queryParam('obj'));
        self::assertSame('1970-01-01 00:00:00.000Z', $request->queryParam('date'));
        self::assertSame('application/json', $request->header('Content-Type'));
        self::assertSame('en-US', $request->header('Accept-Language'));
        self::assertNull($request->header('Authorization'));
    }

    public function testSendUsesAuthTokenLangAndPreservesCustomHeaders(): void
    {
        $token = TestJwt::future();
        $this->client->authStore->save($token, null);
        $this->client->lang = 'de-DE';
        $this->transport->enqueue([]);
        $this->client->send('/api/test', [
            'headers' => [
                'x-custom' => '1',
                'authorization' => 'custom-token',
                'accept-language' => 'fr-FR',
            ],
        ]);
        $request = $this->transport->lastRequest();
        self::assertSame('custom-token', $request->header('Authorization'));
        self::assertSame('fr-FR', $request->header('Accept-Language'));
        self::assertSame('1', $request->header('x-custom'));

        $this->transport->enqueue([]);
        $this->client->send('/api/test');
        $second = $this->transport->lastRequest();
        self::assertSame($token, $second->header('Authorization'));
        self::assertSame('de-DE', $second->header('Accept-Language'));
    }

    public function testSendSerializesJsonBodyAndParsesResponse(): void
    {
        $this->transport->enqueue(['id' => 'rec1', 'count' => 3]);
        $data = $this->client->send('/api/items', [
            'method' => 'POST',
            'body' => [
                'title' => 'hello',
                'count' => 2,
                'ok' => true,
                'tags' => ['a', 'b'],
                'nested' => ['x' => null],
            ],
        ]);
        self::assertSame(['id' => 'rec1', 'count' => 3], $data);
        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('application/json', $request->header('Content-Type'));
        $sent = $request->json();
        self::assertIsArray($sent);
        self::assertSame('hello', $sent['title']);
        self::assertSame(2, $sent['count']);
        self::assertTrue($sent['ok']);
        self::assertSame(['a', 'b'], $sent['tags']);
    }

    public function testSendEncodesEmptyBodyArrayAsJsonObject(): void
    {
        $this->transport->enqueue([]);
        $this->client->send('/api/items', ['method' => 'POST', 'body' => []]);
        self::assertSame('{}', $this->transport->lastRequest()->body);
    }

    public function testSendHandlesEmptyAndNonJsonResponses(): void
    {
        $this->transport->enqueue('', 204);
        self::assertSame([], $this->client->send('/api/delete', ['method' => 'DELETE']));

        $this->transport->enqueue('plain text');
        self::assertSame('plain text', $this->client->send('/api/text'));
    }

    public function testSendAcceptsRawStringBody(): void
    {
        $this->transport->enqueue([]);
        $this->client->send('/api/raw', [
            'method' => 'POST',
            'body' => 'raw-body',
            'headers' => ['Content-Type' => 'text/plain'],
        ]);
        $request = $this->transport->lastRequest();
        self::assertSame('raw-body', $request->body);
        self::assertSame('text/plain', $request->header('Content-Type'));
    }

    public function testSendMovesUnknownTopLevelOptionsIntoQuery(): void
    {
        $this->transport->enqueue([]);
        $this->client->send('/api/items', ['fields' => 'id,title', 'expand' => 'owner']);
        $request = $this->transport->lastRequest();
        self::assertSame('id,title', $request->queryParam('fields'));
        self::assertSame('owner', $request->queryParam('expand'));
    }

    public function testSendMapsApiErrorsToClientResponseError(): void
    {
        $this->transport->enqueue([
            'code' => 400,
            'message' => 'Validation failed.',
            'data' => [
                'title' => ['code' => 'validation_required', 'message' => 'Cannot be blank.'],
            ],
        ], 400);
        try {
            $this->client->send('/api/items', ['method' => 'POST', 'body' => ['title' => '']]);
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(400, $error->status);
            self::assertSame('Validation failed.', $error->getMessage());
            self::assertFalse($error->isAbort);
            self::assertNull($error->originalError);
            self::assertStringEndsWith('/api/items', $error->url);
            self::assertSame('validation_required', $error->data()['title']['code']);
            self::assertSame(400, $error->response['code']);
        }
    }

    public function testSendMapsTransportFailuresToClientResponseError(): void
    {
        $this->transport->onSend(static function (): never {
            throw new RuntimeException('connection refused');
        });
        try {
            $this->client->send('/api/items');
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(0, $error->status);
            self::assertSame('connection refused', $error->getMessage());
            self::assertInstanceOf(RuntimeException::class, $error->originalError);
        }
    }

    public function testBeforeSendAndAfterSendHooksRun(): void
    {
        $called = false;
        $this->client->beforeSend = static function (string $url, array $options) use (&$called): array {
            $called = true;

            return [
                'url' => $url . '?fromHook=1',
                'options' => [
                    'method' => 'POST',
                    'headers' => ['X-Hook' => 'yes'],
                    'query' => ['q' => 'hook'],
                ],
            ];
        };
        $this->client->afterSend = static function (HttpResponse $response, mixed $data): array {
            self::assertSame(200, $response->status);

            return ['wrapped' => $data];
        };
        $this->transport->enqueue(['a' => 1]);
        $data = $this->client->send('/api/hook', ['method' => 'GET']);
        self::assertTrue($called);
        self::assertSame(['wrapped' => ['a' => 1]], $data);
        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('yes', $request->header('X-Hook'));
        self::assertSame('1', $request->queryParam('fromHook'));
        self::assertSame('hook', $request->queryParam('q'));
    }

    public function testCollectionServicesAreCachedAndUsePathPrefix(): void
    {
        $client = new Client('http://example.com/t/acme', transport: $this->transport);
        $this->transport->enqueue([
            'page' => 1,
            'perPage' => 30,
            'totalItems' => 0,
            'totalPages' => 0,
            'items' => [],
        ]);
        $client->collection('posts')->getList();
        $request = $this->transport->lastRequest();
        self::assertSame('/t/acme/api/collections/posts/records', $request->path());
        self::assertStringContainsString('page=1', $request->url);
        self::assertSame($client->collection('posts'), $client->collection('posts'));
        self::assertSame($client->collection('_superusers'), $client->admins());
    }

    public function testClientWiresAllServices(): void
    {
        $client = new Client('http://example.com');
        self::assertSame($client, $client->collections->client);
        self::assertSame($client, $client->files->client);
        self::assertSame($client, $client->logs->client);
        self::assertSame($client, $client->realtime->client);
        self::assertSame($client, $client->health->client);
        self::assertSame($client, $client->backups->client);
        self::assertSame($client, $client->crons->client);
        self::assertSame($client, $client->settings->client);
        self::assertSame($client, $client->sql->client);
        self::assertNotNull($client->createBatch());
    }
}
