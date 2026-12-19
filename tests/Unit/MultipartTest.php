<?php

declare(strict_types=1);

namespace Coronet\Tests\Unit;

use Coronet\Client;
use Coronet\FileUpload;
use Coronet\Tests\Support\MockTransport;
use CURLFile;
use PHPUnit\Framework\TestCase;

final class MultipartTest extends TestCase
{
    private MockTransport $transport;

    private Client $client;

    protected function setUp(): void
    {
        $this->transport = new MockTransport();
        $this->client = new Client('http://example.com', transport: $this->transport);
    }

    public function testMultipartSendsPrimitivesAsFieldsAndObjectsAsJsonPayload(): void
    {
        $this->transport->enqueue(['id' => 'r1']);
        $result = $this->client->collection('items')->create(
            [
                'title' => 'My post',
                'count' => 5,
                'active' => true,
                'owner' => 'user1',
                'missing' => null,
                'nested' => ['a' => 1, 'b' => 'two'],
                'tags' => ['x', 'y'],
                'doc' => new FileUpload(contents: 'hello file', filename: 'hello.txt', contentType: 'text/plain'),
                'other' => new FileUpload(contents: 'second', filename: 'second.txt', contentType: 'text/plain'),
            ],
        );
        self::assertSame('r1', $result->id);
        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        $contentType = $request->header('Content-Type');
        self::assertIsString($contentType);
        self::assertStringStartsWith('multipart/form-data; boundary=', $contentType);
        $boundary = substr($contentType, strlen('multipart/form-data; boundary='));
        $body = $request->body ?? '';

        self::assertStringContainsString('--' . $boundary . "\r\n", $body);
        $parts = $this->parseMultipart($body, $boundary);
        self::assertSame('My post', $this->partContent($parts, 'title'));
        self::assertSame('5', $this->partContent($parts, 'count'));
        self::assertSame('true', $this->partContent($parts, 'active'));
        self::assertSame('user1', $this->partContent($parts, 'owner'));
        self::assertArrayNotHasKey('nested', $parts);
        self::assertArrayNotHasKey('tags', $parts);
        self::assertArrayNotHasKey('missing', $parts);

        self::assertArrayHasKey('@jsonPayload', $parts);
        $payload = json_decode($this->partContent($parts, '@jsonPayload'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['a' => 1, 'b' => 'two'], $payload['nested']);
        self::assertSame(['x', 'y'], $payload['tags']);
        self::assertArrayHasKey('missing', $payload);
        self::assertNull($payload['missing']);

        self::assertArrayHasKey('doc', $parts);
        self::assertSame('hello.txt', $parts['doc']['filename']);
        self::assertSame('text/plain', $parts['doc']['contentType']);
        self::assertSame('hello file', $parts['doc']['content']);

        self::assertArrayHasKey('other', $parts);
        self::assertSame('second.txt', $parts['other']['filename']);
        self::assertSame('second', $parts['other']['content']);
    }

    public function testMultipartWithoutNonScalarsOmitsJsonPayload(): void
    {
        $this->transport->enqueue([]);
        $this->client->collection('items')->create(
            ['title' => 'plain', 'doc' => new FileUpload(contents: 'abc', filename: 'a.bin')],
        );
        $request = $this->transport->lastRequest();
        $contentType = $request->header('Content-Type');
        self::assertIsString($contentType);
        $boundary = substr($contentType, strlen('multipart/form-data; boundary='));
        $parts = $this->parseMultipart($request->body ?? '', $boundary);
        self::assertArrayNotHasKey('@jsonPayload', $parts);
        self::assertSame('plain', $this->partContent($parts, 'title'));
        self::assertSame('abc', $parts['doc']['content']);
        self::assertSame('application/octet-stream', $parts['doc']['contentType']);
    }

    public function testFileUploadSupportsPathAndCurlFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'coronet-upload');
        self::assertIsString($path);
        file_put_contents($path, 'from-file');
        try {
            $upload = new FileUpload($path, contentType: 'text/plain');
            self::assertSame(basename($path), $upload->filename);
            self::assertSame('from-file', $upload->contents);
            self::assertSame('text/plain', $upload->contentType);

            $this->transport->enqueue([]);
            $this->client->collection('items')->create([
                'doc' => new FileUpload($path),
                'curl' => new CURLFile($path, 'text/plain', 'renamed.txt'),
            ]);
            $request = $this->transport->lastRequest();
            $contentType = $request->header('Content-Type');
            self::assertIsString($contentType);
            $boundary = substr($contentType, strlen('multipart/form-data; boundary='));
            $parts = $this->parseMultipart($request->body ?? '', $boundary);
            self::assertSame('from-file', $parts['doc']['content']);
            self::assertSame(basename($path), $parts['doc']['filename']);
            self::assertSame('renamed.txt', $parts['curl']['filename']);
            self::assertSame('text/plain', $parts['curl']['contentType']);
            self::assertSame('from-file', $parts['curl']['content']);
        } finally {
            @unlink($path);
        }
    }

    public function testMultiFileArrayFieldAndMixedArrayField(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'coronet-upload');
        self::assertIsString($path);
        file_put_contents($path, 'one');
        try {
            $this->transport->enqueue([]);
            $this->client->collection('items')->create([
                'attachments' => [
                    new FileUpload(contents: 'one', filename: 'one.txt', contentType: 'text/plain'),
                    new FileUpload(contents: 'two', filename: 'two.txt', contentType: 'text/plain'),
                ],
                'mixed' => [
                    'plain',
                    new CURLFile($path, 'text/plain', 'mixed.txt'),
                ],
            ]);
            $request = $this->transport->lastRequest();
            $contentType = $request->header('Content-Type');
            self::assertIsString($contentType);
            $boundary = substr($contentType, strlen('multipart/form-data; boundary='));
            $body = $request->body ?? '';
            self::assertSame(2, substr_count($body, 'name="attachments"'));
            self::assertStringContainsString("\r\n\r\none\r\n", $body);
            self::assertStringContainsString("\r\n\r\ntwo\r\n", $body);
            $parts = $this->parseMultipart($body, $boundary);
            self::assertSame('mixed.txt', $parts['mixed+']['filename']);
            $payload = json_decode($this->partContent($parts, '@jsonPayload'), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['plain'], $payload['mixed']);
        } finally {
            @unlink($path);
        }
    }

    public function testExplicitFilesOptionIsSupported(): void
    {
        $this->transport->enqueue([]);
        $this->client->send('/api/custom', [
            'method' => 'POST',
            'body' => ['title' => 'explicit'],
            'files' => ['doc' => new FileUpload(contents: 'data', filename: 'data.txt', contentType: 'text/plain')],
        ]);
        $request = $this->transport->lastRequest();
        $contentType = $request->header('Content-Type');
        self::assertIsString($contentType);
        $boundary = substr($contentType, strlen('multipart/form-data; boundary='));
        $parts = $this->parseMultipart($request->body ?? '', $boundary);
        self::assertSame('explicit', $this->partContent($parts, 'title'));
        self::assertSame('data', $parts['doc']['content']);
    }

    /**
     * @return array<string, array{filename: ?string, contentType: ?string, content: string}>
     */
    private function parseMultipart(string $body, string $boundary): array
    {
        $parts = [];
        $chunks = explode('--' . $boundary, $body);
        foreach ($chunks as $chunk) {
            if ($chunk === '' || str_starts_with($chunk, "--")) {
                continue;
            }
            $chunk = ltrim($chunk, "\r\n");
            if ($chunk === '') {
                continue;
            }
            $chunk = preg_replace('/\r\n$/', '', $chunk) ?? $chunk;
            $split = strpos($chunk, "\r\n\r\n");
            if ($split === false) {
                continue;
            }
            $rawHeaders = substr($chunk, 0, $split);
            $content = substr($chunk, $split + 4);
            $name = null;
            $filename = null;
            $partContentType = null;
            foreach (explode("\r\n", $rawHeaders) as $line) {
                if (preg_match('/\bname="([^"]*)"/i', $line, $m)) {
                    $name = $m[1];
                }
                if (preg_match('/filename="([^"]*)"/i', $line, $m)) {
                    $filename = $m[1];
                }
                if (preg_match('/^Content-Type:\s*(.+)$/i', $line, $m)) {
                    $partContentType = trim($m[1]);
                }
            }
            if ($name !== null) {
                $parts[$name] = [
                    'filename' => $filename,
                    'contentType' => $partContentType,
                    'content' => $content,
                ];
            }
        }

        return $parts;
    }

    /**
     * @param array<string, array{filename: ?string, contentType: ?string, content: string}> $parts
     */
    private function partContent(array $parts, string $name): string
    {
        self::assertArrayHasKey($name, $parts);

        return $parts[$name]['content'];
    }
}
