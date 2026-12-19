<?php

declare(strict_types=1);

namespace Coronet\Tests\Unit;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\Record;
use Coronet\Tests\Support\MockTransport;
use Coronet\Tests\Support\TestJwt;
use PHPUnit\Framework\TestCase;

final class FileServiceTest extends TestCase
{
    private MockTransport $transport;

    private Client $client;

    protected function setUp(): void
    {
        $this->transport = new MockTransport();
        $this->client = new Client('http://example.com', transport: $this->transport);
    }

    private function record(string $id = 'r1', string $collectionId = 'c1', string $collectionName = 'posts'): Record
    {
        return new Record([
            'id' => $id,
            'collectionId' => $collectionId,
            'collectionName' => $collectionName,
        ]);
    }

    public function testGetUrlBuildsEncodedAbsoluteUrlAndQueryParameters(): void
    {
        $record = $this->record();
        self::assertSame(
            'http://example.com/api/files/c1/r1/my%20file.txt',
            $this->client->files->getURL($record, 'my file.txt'),
        );
        self::assertSame(
            'http://example.com/api/files/c1/r1/my%20file.txt?thumb=100x100&download=true&token=tok%2B1',
            $this->client->files->getURL($record, 'my file.txt', [
                'thumb' => '100x100',
                'download' => true,
                'token' => 'tok+1',
            ]),
        );
        self::assertSame(
            'http://example.com/api/files/c1/r1/f.txt?thumb=50x50',
            $this->client->files->getURL($record, 'f.txt', [
                'thumb' => '50x50',
                'download' => false,
            ]),
        );
        self::assertSame(
            'http://example.com/api/files/c1/r1/f.txt',
            $this->client->files->getURL($record, 'f.txt', ['download' => false]),
        );
    }

    public function testGetUrlFallsBackToCollectionNameAndReturnsEmptyWhenDataMissing(): void
    {
        self::assertSame(
            'http://example.com/api/files/posts/r1/f.txt',
            $this->client->files->getURL($this->record(collectionId: ''), 'f.txt'),
        );
        self::assertSame('', $this->client->files->getURL($this->record(id: ''), 'f.txt'));
        self::assertSame('', $this->client->files->getURL($this->record(), ''));
        self::assertSame(
            '',
            $this->client->files->getURL($this->record(collectionId: '', collectionName: ''), 'f.txt'),
        );
    }

    public function testGetUrlRespectsPathPrefixBaseUrls(): void
    {
        $prefixed = new Client('https://example.com/t/acme/');
        self::assertSame(
            'https://example.com/t/acme/api/files/c1/r1/a%20b.png?thumb=10x10',
            $prefixed->files->getURL($this->record(), 'a b.png', ['thumb' => '10x10']),
        );
    }

    public function testGetTokenPostsToFilesTokenEndpointWithAuthAndOptions(): void
    {
        $token = TestJwt::future('u1', 'users');
        $this->client->authStore->save($token, null);
        $this->transport->enqueue(['token' => 'file-token-1']);

        $result = $this->client->files->getToken([
            'query' => ['q' => 'a b'],
            'headers' => ['X-Custom' => '1'],
        ]);
        self::assertSame('file-token-1', $result);

        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/api/files/token', $request->path());
        self::assertSame('a b', $request->queryParam('q'));
        self::assertSame('1', $request->header('X-Custom'));
        self::assertSame($token, $request->header('Authorization'));
    }

    public function testGetTokenReturnsEmptyStringWhenResponseHasNoToken(): void
    {
        $this->transport->enqueue([]);
        self::assertSame('', $this->client->files->getToken());
    }

    public function testGetTokenMapsErrorsToClientResponseError(): void
    {
        $this->transport->enqueue([
            'status' => 401,
            'message' => 'The request requires valid record authorization token.',
            'data' => [],
        ], 401);
        try {
            $this->client->files->getToken();
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(401, $error->status);
            self::assertSame('The request requires valid record authorization token.', $error->getMessage());
            self::assertFalse($error->isAbort);
            self::assertSame([], $error->data());
        }
    }
}
