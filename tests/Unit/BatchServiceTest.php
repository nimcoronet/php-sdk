<?php

declare(strict_types=1);

namespace Coronet\Tests\Unit;

use Coronet\Batch\BatchResult;
use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\FileUpload;
use Coronet\Tests\Support\MockTransport;
use Coronet\Tests\Support\TestJwt;
use PHPUnit\Framework\TestCase;

final class BatchServiceTest extends TestCase
{
    private MockTransport $transport;

    private Client $client;

    protected function setUp(): void
    {
        $this->transport = new MockTransport();
        $this->client = new Client('http://example.com', transport: $this->transport);
    }

    public function testSendPostsRequestsArrayAndParsesResults(): void
    {
        $token = TestJwt::future('u1', 'users');
        $this->client->authStore->save($token, null);
        $this->transport->enqueue([
            ['status' => 200, 'body' => ['id' => 'r1', 'title' => 'created']],
            ['status' => 200, 'body' => ['id' => 'r2', 'title' => 'updated']],
            ['status' => 200, 'body' => ['id' => 'r3', 'title' => 'upserted']],
            ['status' => 204, 'body' => null],
        ]);

        $batch = $this->client->createBatch();
        $posts = $batch->collection('posts');
        self::assertSame($posts, $batch->collection('posts'));
        $posts->create(
            ['title' => 'created', 'count' => 2],
            [
                'expand' => 'owner',
                'query' => ['x' => 'a b'],
                'headers' => ['X-Sub' => '1'],
            ],
        );
        $posts->update('r 1', ['title' => 'updated'], ['fields' => 'id,title']);
        $posts->upsert(['id' => 'r3', 'title' => 'upserted']);
        $batch->collection('other')->delete('r4', ['query' => ['q' => 'x']]);

        $results = $batch->send([
            'query' => ['batchQuery' => 'yes'],
            'headers' => ['X-Batch' => '1'],
        ]);

        self::assertCount(4, $results);
        self::assertInstanceOf(BatchResult::class, $results[0]);
        self::assertSame(200, $results[0]->status);
        self::assertSame('r1', $results[0]->body['id']);
        self::assertSame('created', $results[0]->body['title']);
        self::assertSame('created', $results[0]['body']['title']);
        self::assertSame(200, $results[1]->status);
        self::assertSame('updated', $results[1]->body['title']);
        self::assertSame(200, $results[2]->status);
        self::assertSame('upserted', $results[2]->body['title']);
        self::assertSame(204, $results[3]->status);
        self::assertNull($results[3]->body);

        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/api/batch', $request->path());
        self::assertSame('yes', $request->queryParam('batchQuery'));
        self::assertSame('1', $request->header('X-Batch'));
        self::assertSame($token, $request->header('Authorization'));
        self::assertStringStartsWith('application/json', (string) $request->header('Content-Type'));

        $payload = $request->json();
        self::assertIsArray($payload);
        $requests = $payload['requests'];
        self::assertIsArray($requests);
        self::assertCount(4, $requests);

        $create = $requests[0];
        self::assertSame('POST', $create['method']);
        self::assertStringStartsWith('/api/collections/posts/records?', $create['url']);
        self::assertStringContainsString('x=a%20b', $create['url']);
        self::assertStringContainsString('expand=owner', $create['url']);
        self::assertSame('1', $create['headers']['X-Sub']);
        self::assertSame('created', $create['body']['title']);
        self::assertSame(2, $create['body']['count']);

        $update = $requests[1];
        self::assertSame('PATCH', $update['method']);
        self::assertSame('/api/collections/posts/records/r%201?fields=id%2Ctitle', $update['url']);
        self::assertSame('updated', $update['body']['title']);

        $upsert = $requests[2];
        self::assertSame('PUT', $upsert['method']);
        self::assertSame('/api/collections/posts/records', $upsert['url']);
        self::assertSame('r3', $upsert['body']['id']);

        $delete = $requests[3];
        self::assertSame('DELETE', $delete['method']);
        self::assertSame('/api/collections/other/records/r4?q=x', $delete['url']);
        self::assertSame([], $delete['headers']);
        self::assertSame([], $delete['body']);
    }

    public function testSendUsesMultipartJsonPayloadAndPerRequestFileKeysWhenFilesPresent(): void
    {
        $this->transport->enqueue([
            ['status' => 200, 'body' => ['id' => 'r1', 'doc' => 'hello_abc.txt']],
            ['status' => 200, 'body' => ['id' => 'r2', 'doc' => 'second_def.txt']],
        ]);

        $batch = $this->client->createBatch();
        $batch->collection('posts')->create([
            'title' => 'with file',
            'meta' => ['tags' => ['a', 'b']],
            'doc' => new FileUpload(contents: 'hello bytes', filename: 'hello.txt', contentType: 'text/plain'),
        ]);
        $batch->collection('posts')->create([
            'title' => 'embedded file',
        ], [
            'files' => [
                'doc' => new FileUpload(contents: 'second bytes', filename: 'second.txt', contentType: 'text/plain'),
            ],
        ]);

        $results = $batch->send();
        self::assertCount(2, $results);
        self::assertSame('r1', $results[0]->body['id']);

        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/api/batch', $request->path());
        $contentType = $request->header('Content-Type');
        self::assertIsString($contentType);
        self::assertStringStartsWith('multipart/form-data; boundary=', $contentType);
        $raw = $request->body ?? '';
        self::assertStringContainsString('name="@jsonPayload"', $raw);

        $marker = 'name="@jsonPayload"';
        $afterHeader = substr($raw, strpos($raw, $marker));
        $contentStart = strpos($afterHeader, "\r\n\r\n");
        self::assertIsInt($contentStart);
        $contentStart += 4;
        $payloadEnd = strpos($afterHeader, "\r\n--", $contentStart);
        self::assertIsInt($payloadEnd);
        $payload = json_decode(substr($afterHeader, $contentStart, $payloadEnd - $contentStart), true);
        self::assertIsArray($payload);
        $requests = $payload['requests'];
        self::assertIsArray($requests);
        self::assertCount(2, $requests);

        $first = $requests[0];
        self::assertSame('with file', $first['body']['title']);
        self::assertArrayNotHasKey('doc', $first['body']);
        self::assertSame(['a', 'b'], $first['body']['meta']['tags']);

        $second = $requests[1];
        self::assertSame('embedded file', $second['body']['title']);
        self::assertArrayNotHasKey('doc', $second['body']);

        self::assertStringContainsString('name="requests.0.doc"; filename="hello.txt"', $raw);
        self::assertStringContainsString('hello bytes', $raw);
        self::assertStringContainsString('name="requests.1.doc"; filename="second.txt"', $raw);
        self::assertStringContainsString('second bytes', $raw);
    }

    public function testSendMapsBatchErrorsToClientResponseError(): void
    {
        $this->transport->enqueue([
            'status' => 400,
            'message' => 'Batch transaction failed.',
            'data' => [
                'requests' => [
                    '0' => ['code' => 'batch_request_failed', 'message' => 'Batch request failed.'],
                ],
            ],
        ], 400);
        $batch = $this->client->createBatch();
        $batch->collection('posts')->create(['title' => '']);
        try {
            $batch->send();
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(400, $error->status);
            self::assertSame('Batch transaction failed.', $error->getMessage());
            self::assertArrayHasKey('requests', $error->data());
            self::assertSame(1, $this->transport->count());
        }
    }

    public function testSendHandlesEmptyResultsAndNonObjectBodies(): void
    {
        $this->transport->enqueue('[]');
        self::assertSame([], $this->client->createBatch()->send());

        $this->transport->enqueue('[{"status":201,"body":[1,2,3]}]');
        $results = $this->client->createBatch()->send();
        self::assertCount(1, $results);
        self::assertSame(201, $results[0]->status);
        self::assertSame([1, 2, 3], $results[0]->body);
    }
}
