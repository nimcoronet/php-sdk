<?php

declare(strict_types=1);

namespace Coronet\Tests\Unit;

use Coronet\AppleClientSecret;
use Coronet\BackupFileInfo;
use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\Collection;
use Coronet\CronJob;
use Coronet\FileUpload;
use Coronet\HealthCheck;
use Coronet\HourlyStats;
use Coronet\LogEntry;
use Coronet\Record;
use Coronet\SqlColumn;
use Coronet\SqlResult;
use Coronet\Tests\Support\MockTransport;
use Coronet\Tests\Support\TestJwt;
use PHPUnit\Framework\TestCase;

final class AdminServicesTest extends TestCase
{
    private MockTransport $transport;

    private Client $client;

    protected function setUp(): void
    {
        $this->transport = new MockTransport();
        $this->client = new Client('http://example.com', transport: $this->transport);
    }

    // ------------------------------------------------------------------
    // CollectionService

    public function testCollectionGetListBuildsQueryAndDecodesResultList(): void
    {
        $token = TestJwt::future();
        $this->client->authStore->save($token, null);
        $this->transport->enqueue([
            'page' => 2,
            'perPage' => 10,
            'totalItems' => 3,
            'totalPages' => 1,
            'items' => [
                [
                    'id' => 'c1',
                    'name' => 'posts',
                    'type' => 'base',
                    'system' => false,
                    'fields' => [['name' => 'title']],
                    'indexes' => [],
                ],
                ['id' => 'c2', 'name' => 'users', 'type' => 'auth', 'system' => true],
            ],
        ]);
        $result = $this->client->collections->getList(2, 10, [
            'filter' => "type = 'base'",
            'sort' => '-created',
            'fields' => 'id,name,type',
            'skipTotal' => true,
            'query' => ['extra' => 'yes'],
            'headers' => ['X-Test' => '1'],
        ]);
        self::assertSame(2, $result->page);
        self::assertSame(10, $result->perPage);
        self::assertSame(3, $result->totalItems);
        self::assertSame(1, $result->totalPages);
        self::assertCount(2, $result);
        self::assertContainsOnlyInstancesOf(Collection::class, $result->items);
        self::assertInstanceOf(Record::class, $result->items[0]);
        self::assertSame(['posts', 'users'], array_map(static fn (Record $r): string => (string) $r->name, $result->items));
        self::assertSame('base', $result->items[0]->type);
        self::assertFalse($result->items[0]->system);
        self::assertCount(1, $result->items[0]->fields);
        self::assertTrue($result->items[1]->system);
        $first = $result->items[0];
        self::assertInstanceOf(Collection::class, $first);
        self::assertSame('posts', $first->getString('name'));
        self::assertSame('fallback', $first->getString('missing', 'fallback'));
        self::assertFalse($first->getBoolean('system'));
        self::assertTrue($result->items[1]->getBoolean('system'));
        self::assertSame('posts', $first['name']);
        self::assertSame(['id' => 'c1', 'name' => 'posts', 'type' => 'base', 'system' => false, 'fields' => [['name' => 'title']], 'indexes' => []], $first->toJson());

        $request = $this->transport->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/api/collections', $request->path());
        self::assertSame('2', $request->queryParam('page'));
        self::assertSame('10', $request->queryParam('perPage'));
        self::assertSame("type = 'base'", $request->queryParam('filter'));
        self::assertSame('-created', $request->queryParam('sort'));
        self::assertSame('id,name,type', $request->queryParam('fields'));
        self::assertSame('1', $request->queryParam('skipTotal'));
        self::assertSame('yes', $request->queryParam('extra'));
        self::assertSame('1', $request->header('X-Test'));
        self::assertSame($token, $request->header('Authorization'));
    }

    public function testCollectionGetFullListPaginatesWithSkipTotal(): void
    {
        $this->transport->enqueue([
            'page' => 1,
            'perPage' => 2,
            'items' => [
                ['id' => 'a', 'name' => 'a'],
                ['id' => 'b', 'name' => 'b'],
            ],
        ]);
        $this->transport->enqueue([
            'page' => 2,
            'perPage' => 2,
            'items' => [['id' => 'c', 'name' => 'c']],
        ]);
        $items = $this->client->collections->getFullList(['filter' => 'system=false'], 2);
        self::assertSame(['a', 'b', 'c'], array_map(static fn (Collection $c): string => (string) $c->name, $items));
        self::assertCount(2, $this->transport->requests);
        $first = $this->transport->request(0);
        $second = $this->transport->request(1);
        self::assertSame('/api/collections', $first->path());
        self::assertSame('1', $first->queryParam('page'));
        self::assertSame('2', $first->queryParam('perPage'));
        self::assertSame('1', $first->queryParam('skipTotal'));
        self::assertSame('system=false', $first->queryParam('filter'));
        self::assertSame('2', $second->queryParam('page'));
    }

    public function testCollectionGetOneEncodesIdAndRejectsEmptyId(): void
    {
        try {
            $this->client->collections->getOne('');
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(404, $error->status);
            self::assertSame('Missing required record id.', $error->getMessage());
        }
        self::assertSame(0, $this->transport->count());

        $this->transport->enqueue([
            'id' => 'pbc_1',
            'name' => 'posts',
            'type' => 'base',
            'listRule' => '',
            'viewRule' => null,
        ]);
        $collection = $this->client->collections->getOne('a b', [
            'fields' => 'id,name',
            'query' => ['q' => '1'],
        ]);
        self::assertSame('pbc_1', $collection->id);
        self::assertSame('posts', $collection->name);
        self::assertSame('', $collection->listRule);
        self::assertNull($collection->viewRule);
        self::assertNull($collection->get('deleteRule'));
        $request = $this->transport->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/api/collections/a%20b', $request->path());
        self::assertSame('id,name', $request->queryParam('fields'));
        self::assertSame('1', $request->queryParam('q'));
    }

    public function testCollectionCreateAndUpdateSendJsonBody(): void
    {
        $this->transport->enqueue(['id' => 'c1', 'name' => 'notes', 'type' => 'base']);
        $created = $this->client->collections->create([
            'name' => 'notes',
            'type' => 'base',
            'fields' => [['name' => 'title', 'type' => 'text']],
        ], [
            'fields' => 'id,name,type',
            'query' => ['x' => 'y'],
        ]);
        self::assertSame('c1', $created->id);
        $createRequest = $this->transport->lastRequest();
        self::assertSame('POST', $createRequest->method);
        self::assertSame('/api/collections', $createRequest->path());
        self::assertSame('id,name,type', $createRequest->queryParam('fields'));
        self::assertSame('y', $createRequest->queryParam('x'));
        $createBody = $createRequest->json();
        self::assertIsArray($createBody);
        self::assertSame('notes', $createBody['name']);
        self::assertSame('text', $createBody['fields'][0]['type']);

        $this->transport->enqueue(['id' => 'c1', 'name' => 'notes', 'type' => 'base', 'listRule' => '']);
        $updated = $this->client->collections->update('c1', ['listRule' => ''], [
            'headers' => ['X-Update' => '1'],
        ]);
        self::assertInstanceOf(Collection::class, $updated);
        self::assertSame('', $updated->listRule);
        $updateRequest = $this->transport->lastRequest();
        self::assertSame('PATCH', $updateRequest->method);
        self::assertSame('/api/collections/c1', $updateRequest->path());
        self::assertSame('1', $updateRequest->header('X-Update'));
        $updateBody = $updateRequest->json();
        self::assertIsArray($updateBody);
        self::assertSame('', $updateBody['listRule']);
    }

    public function testCollectionDeleteTruncateImportAndScaffolds(): void
    {
        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->collections->delete('c1'));
        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->collections->truncate('posts'));
        $this->transport->enqueue(null, 204);
        $imported = $this->client->collections->import([
            new Collection(['name' => 'imported', 'type' => 'base']),
            ['name' => 'imported_map', 'type' => 'base'],
        ], true);
        self::assertTrue($imported);
        $this->transport->enqueue([
            'base' => ['id' => '', 'name' => '', 'type' => 'base', 'fields' => []],
            'auth' => ['id' => '', 'name' => '', 'type' => 'auth', 'fields' => []],
            'view' => ['id' => '', 'name' => '', 'type' => 'view', 'fields' => []],
        ]);
        $scaffolds = $this->client->collections->getScaffolds();
        self::assertSame(['base', 'auth', 'view'], array_keys($scaffolds));
        self::assertInstanceOf(Collection::class, $scaffolds['auth']);
        self::assertSame('auth', $scaffolds['auth']->type);

        $deleteRequest = $this->transport->request(0);
        self::assertSame('DELETE', $deleteRequest->method);
        self::assertSame('/api/collections/c1', $deleteRequest->path());
        $truncateRequest = $this->transport->request(1);
        self::assertSame('DELETE', $truncateRequest->method);
        self::assertSame('/api/collections/posts/truncate', $truncateRequest->path());
        $importRequest = $this->transport->request(2);
        self::assertSame('PUT', $importRequest->method);
        self::assertSame('/api/collections/import', $importRequest->path());
        $importBody = $importRequest->json();
        self::assertIsArray($importBody);
        self::assertTrue($importBody['deleteMissing']);
        self::assertSame('imported', $importBody['collections'][0]['name']);
        self::assertSame('imported_map', $importBody['collections'][1]['name']);
        self::assertTrue(array_is_list($importBody['collections']));
        $scaffoldRequest = $this->transport->request(3);
        self::assertSame('GET', $scaffoldRequest->method);
        self::assertSame('/api/collections/meta/scaffolds', $scaffoldRequest->path());
    }

    // ------------------------------------------------------------------
    // SettingsService

    public function testSettingsGetAllUpdateAndTestS3(): void
    {
        $token = TestJwt::future();
        $this->client->authStore->save($token, null);
        $this->transport->enqueue([
            'meta' => ['appName' => 'Acme'],
            'batch' => ['enabled' => false],
        ]);
        $all = $this->client->settings->getAll([
            'fields' => 'meta,batch',
            'query' => ['x' => '1'],
        ]);
        self::assertSame('Acme', $all['meta']['appName']);
        $getRequest = $this->transport->lastRequest();
        self::assertSame('GET', $getRequest->method);
        self::assertSame('/api/settings', $getRequest->path());
        self::assertSame('meta,batch', $getRequest->queryParam('fields'));
        self::assertSame('1', $getRequest->queryParam('x'));
        self::assertSame($token, $getRequest->header('Authorization'));

        $this->transport->enqueue(['meta' => ['appName' => 'Renamed']]);
        $updated = $this->client->settings->update(
            ['meta' => ['appName' => 'Renamed']],
            ['headers' => ['X-Test' => '1']],
        );
        self::assertSame('Renamed', $updated['meta']['appName']);
        $patchRequest = $this->transport->lastRequest();
        self::assertSame('PATCH', $patchRequest->method);
        self::assertSame('/api/settings', $patchRequest->path());
        self::assertSame('1', $patchRequest->header('X-Test'));
        $patchBody = $patchRequest->json();
        self::assertIsArray($patchBody);
        self::assertSame('Renamed', $patchBody['meta']['appName']);

        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->settings->testS3());
        $s3Request = $this->transport->lastRequest();
        self::assertSame('POST', $s3Request->method);
        self::assertSame('/api/settings/test/s3', $s3Request->path());
        $s3Body = $s3Request->json();
        self::assertIsArray($s3Body);
        self::assertSame('storage', $s3Body['filesystem']);

        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->settings->testS3('backups', ['query' => ['q' => '2']]));
        $s3BackupsRequest = $this->transport->lastRequest();
        $s3BackupsBody = $s3BackupsRequest->json();
        self::assertIsArray($s3BackupsBody);
        self::assertSame('backups', $s3BackupsBody['filesystem']);
        self::assertSame('2', $s3BackupsRequest->queryParam('q'));
    }

    public function testSettingsTestEmailAndAppleClientSecret(): void
    {
        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->settings->testEmail(
            'users',
            'test@example.com',
            'verification',
            ['query' => ['x' => '1']],
        ));
        $emailRequest = $this->transport->lastRequest();
        self::assertSame('POST', $emailRequest->method);
        self::assertSame('/api/settings/test/email', $emailRequest->path());
        self::assertSame('1', $emailRequest->queryParam('x'));
        $emailBody = $emailRequest->json();
        self::assertIsArray($emailBody);
        self::assertSame('users', $emailBody['collection']);
        self::assertSame('test@example.com', $emailBody['email']);
        self::assertSame('verification', $emailBody['template']);

        $this->transport->enqueue(['secret' => 'generated.jwt.value']);
        $secret = $this->client->settings->generateAppleClientSecret(
            'com.example.web',
            '1234567890',
            '1234567891',
            "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----",
            3600,
        );
        self::assertInstanceOf(AppleClientSecret::class, $secret);
        self::assertSame('generated.jwt.value', $secret->secret);
        $appleRequest = $this->transport->lastRequest();
        self::assertSame('POST', $appleRequest->method);
        self::assertSame('/api/settings/apple/generate-client-secret', $appleRequest->path());
        $appleBody = $appleRequest->json();
        self::assertIsArray($appleBody);
        self::assertSame('com.example.web', $appleBody['clientId']);
        self::assertSame('1234567890', $appleBody['teamId']);
        self::assertSame('1234567891', $appleBody['keyId']);
        self::assertSame(3600, $appleBody['duration']);
    }

    public function testSettingsTestS3ErrorMapsToClientResponseError(): void
    {
        $this->transport->enqueue([
            'status' => 400,
            'message' => 'Failed to test the S3 filesystem. Raw error: S3 storage filesystem is not enabled',
            'data' => [],
        ], 400);
        try {
            $this->client->settings->testS3('storage');
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(400, $error->status);
            self::assertSame(
                'Failed to test the S3 filesystem. Raw error: S3 storage filesystem is not enabled',
                $error->getMessage(),
            );
            self::assertSame([], $error->data());
        }
    }

    // ------------------------------------------------------------------
    // LogService

    public function testLogsGetListDecodesResultListAndSendsQueryOptions(): void
    {
        $this->transport->enqueue([
            'page' => 1,
            'perPage' => 30,
            'totalItems' => 1,
            'totalPages' => 1,
            'items' => [[
                'id' => 'log1',
                'created' => '2024-01-02 03:04:05.000Z',
                'level' => 8,
                'message' => 'GET /api/health',
                'data' => ['status' => 500],
            ]],
        ]);
        $result = $this->client->logs->getList(1, 30, [
            'filter' => 'data.status>200',
            'sort' => '-created',
            'fields' => 'id,message',
            'skipTotal' => false,
            'query' => ['extra' => '1'],
            'headers' => ['X-Log' => 'yes'],
        ]);
        self::assertSame(1, $result->totalItems);
        self::assertInstanceOf(LogEntry::class, $result->items[0]);
        $log = $result->items[0];
        self::assertSame('log1', $log->id);
        self::assertSame('2024-01-02 03:04:05.000Z', $log->created);
        self::assertSame('', $log->updated);
        self::assertSame(8, $log->level);
        self::assertSame('GET /api/health', $log->message);
        self::assertSame(500, $log->get('data.status'));
        $request = $this->transport->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/api/logs', $request->path());
        self::assertSame('1', $request->queryParam('page'));
        self::assertSame('30', $request->queryParam('perPage'));
        self::assertSame('data.status>200', $request->queryParam('filter'));
        self::assertSame('-created', $request->queryParam('sort'));
        self::assertSame('id,message', $request->queryParam('fields'));
        self::assertSame('0', $request->queryParam('skipTotal'));
        self::assertSame('1', $request->queryParam('extra'));
        self::assertSame('yes', $request->header('X-Log'));
    }

    public function testLogsGetOneEncodesIdAndRejectsEmptyId(): void
    {
        try {
            $this->client->logs->getOne('');
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(404, $error->status);
            self::assertSame('Missing required log id.', $error->getMessage());
        }
        self::assertSame(0, $this->transport->count());

        $this->transport->enqueue([
            'id' => 'a b',
            'created' => '2024-01-02 03:04:05.000Z',
            'level' => 0,
            'message' => 'GET /api/health',
            'data' => ['status' => 200],
        ]);
        $log = $this->client->logs->getOne('a b', ['fields' => 'id,message']);
        self::assertSame('a b', $log->id);
        self::assertSame(0, $log->level);
        $request = $this->transport->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/api/logs/a%20b', $request->path());
        self::assertSame('id,message', $request->queryParam('fields'));
    }

    public function testLogsGetStatsDecodesHourlyStatsAndSupportsFilter(): void
    {
        $this->transport->enqueue([
            ['date' => '2022-05-01 10:00:00.000Z', 'total' => 1],
            ['date' => '2022-05-02 10:00:00.000Z', 'total' => 2],
        ]);
        $stats = $this->client->logs->getStats();
        self::assertCount(2, $stats);
        self::assertInstanceOf(HourlyStats::class, $stats[0]);
        self::assertSame(1, $stats[0]->total);
        self::assertSame('2022-05-01 10:00:00.000Z', $stats[0]->date);
        self::assertSame(2, $stats[1]->total);
        $request = $this->transport->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/api/logs/stats', $request->path());

        $this->transport->enqueue([['date' => '2022-05-03 10:00:00.000Z', 'total' => 5]]);
        $filtered = $this->client->logs->getStats('level>=8', [
            'query' => ['x' => '1'],
            'fields' => 'date,total',
        ]);
        self::assertCount(1, $filtered);
        self::assertSame(5, $filtered[0]->total);
        $filteredRequest = $this->transport->lastRequest();
        self::assertSame('level>=8', $filteredRequest->queryParam('filter'));
        self::assertSame('date,total', $filteredRequest->queryParam('fields'));
        self::assertSame('1', $filteredRequest->queryParam('x'));

        $this->transport->enqueue([]);
        $viaOptions = $this->client->logs->getStats(['filter' => 'level>=4']);
        self::assertSame([], $viaOptions);
        self::assertSame('level>=4', $this->transport->lastRequest()->queryParam('filter'));
    }

    // ------------------------------------------------------------------
    // BackupService

    public function testBackupsGetFullListCreateUploadDeleteRestoreAndDownloadUrl(): void
    {
        $this->transport->enqueue([[
            'key' => 'pb_backup_1.zip',
            'size' => 123,
            'modified' => '2024-01-02 03:04:05.000Z',
        ]]);
        $backups = $this->client->backups->getFullList(['query' => ['q' => '1']]);
        self::assertCount(1, $backups);
        self::assertInstanceOf(BackupFileInfo::class, $backups[0]);
        self::assertSame('pb_backup_1.zip', $backups[0]->key);
        self::assertSame(123, $backups[0]->size);
        self::assertSame('2024-01-02 03:04:05.000Z', $backups[0]->modified);
        $listRequest = $this->transport->lastRequest();
        self::assertSame('GET', $listRequest->method);
        self::assertSame('/api/backups', $listRequest->path());
        self::assertSame('1', $listRequest->queryParam('q'));

        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->backups->create('my_backup.zip'));
        $createRequest = $this->transport->lastRequest();
        self::assertSame('POST', $createRequest->method);
        self::assertSame('/api/backups', $createRequest->path());
        $createBody = $createRequest->json();
        self::assertIsArray($createBody);
        self::assertSame('my_backup.zip', $createBody['name']);

        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->backups->upload(
            new FileUpload(contents: "\x01\x02\x03", filename: 'upload.zip', contentType: 'application/zip'),
        ));
        $uploadRequest = $this->transport->lastRequest();
        self::assertSame('POST', $uploadRequest->method);
        self::assertSame('/api/backups/upload', $uploadRequest->path());
        $contentType = $uploadRequest->header('Content-Type');
        self::assertIsString($contentType);
        self::assertStringStartsWith('multipart/form-data; boundary=', $contentType);
        self::assertIsString($uploadRequest->body);
        self::assertStringContainsString('name="file"; filename="upload.zip"', $uploadRequest->body);
        self::assertStringContainsString('Content-Type: application/zip', $uploadRequest->body);

        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->backups->upload(
            ['file' => new FileUpload(contents: 'zip', filename: 'other.zip', contentType: 'application/zip')],
            ['query' => ['x' => '1']],
        ));
        $uploadSecond = $this->transport->lastRequest();
        $uploadSecondBody = $uploadSecond->body;
        self::assertIsString($uploadSecondBody);
        self::assertStringContainsString('name="file"; filename="other.zip"', $uploadSecondBody);
        self::assertSame('1', $uploadSecond->queryParam('x'));

        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->backups->delete('a b.zip'));
        $deleteRequest = $this->transport->lastRequest();
        self::assertSame('DELETE', $deleteRequest->method);
        self::assertSame('/api/backups/a%20b.zip', $deleteRequest->path());

        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->backups->restore('my backup.zip', ['query' => ['x' => '1']]));
        $restoreRequest = $this->transport->lastRequest();
        self::assertSame('POST', $restoreRequest->method);
        self::assertSame('/api/backups/my%20backup.zip/restore', $restoreRequest->path());
        self::assertSame('1', $restoreRequest->queryParam('x'));

        $url = $this->client->backups->getDownloadURL('tok en', 'my backup.zip');
        self::assertSame(
            'http://example.com/api/backups/my%20backup.zip?token=tok%20en',
            $url,
        );
        $urlWithQuery = $this->client->backups->getDownloadURL('tok', 'a.zip', ['download' => 1]);
        self::assertSame(
            'http://example.com/api/backups/a.zip?download=1&token=tok',
            $urlWithQuery,
        );
        $urlWithToken = $this->client->backups->getDownloadURL('ignored', 'a.zip', ['token' => 'explicit']);
        self::assertSame(
            'http://example.com/api/backups/a.zip?token=explicit',
            $urlWithToken,
        );
    }

    // ------------------------------------------------------------------
    // CronService

    public function testCronsGetFullListAndRun(): void
    {
        $this->transport->enqueue([
            ['id' => '__pbLogsCleanup__', 'expression' => '0 */6 * * *'],
            ['id' => 'custom', 'expression' => '* * * * *'],
        ]);
        $jobs = $this->client->crons->getFullList(['query' => ['q' => '1']]);
        self::assertCount(2, $jobs);
        self::assertInstanceOf(CronJob::class, $jobs[0]);
        self::assertSame('__pbLogsCleanup__', $jobs[0]->id);
        self::assertSame('0 */6 * * *', $jobs[0]->expression);
        self::assertSame('custom', $jobs[1]->id);
        $listRequest = $this->transport->lastRequest();
        self::assertSame('GET', $listRequest->method);
        self::assertSame('/api/crons', $listRequest->path());
        self::assertSame('1', $listRequest->queryParam('q'));

        $this->transport->enqueue(null, 204);
        self::assertTrue($this->client->crons->run('job/id'));
        $runRequest = $this->transport->lastRequest();
        self::assertSame('POST', $runRequest->method);
        self::assertSame('/api/crons/job%2Fid', $runRequest->path());
    }

    // ------------------------------------------------------------------
    // HealthService

    public function testHealthCheckDecodesPayload(): void
    {
        $this->transport->enqueue([
            'code' => 200,
            'message' => 'API is healthy.',
            'data' => ['canBackup' => true, 'realIP' => '127.0.0.1'],
        ]);
        $health = $this->client->health->check();
        self::assertInstanceOf(HealthCheck::class, $health);
        self::assertSame(200, $health->code);
        self::assertSame('API is healthy.', $health->message);
        self::assertTrue($health->get('data.canBackup'));
        self::assertSame('127.0.0.1', $health->data['realIP']);
        $request = $this->transport->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/api/health', $request->path());
    }

    // ------------------------------------------------------------------
    // SqlService

    public function testSqlExecutePostsQueryAndDecodesResult(): void
    {
        $this->transport->enqueue([
            'execTime' => 3,
            'affectedRows' => 0,
            'columns' => [['name' => 'value', 'type' => 'TEXT', 'nullable' => true]],
            'rows' => [['1', null, 2]],
        ]);
        $result = $this->client->sql->execute('SELECT 1 AS value', [
            'query' => ['x' => '1'],
            'headers' => ['X-SQL' => 'yes'],
        ]);
        self::assertInstanceOf(SqlResult::class, $result);
        self::assertSame(3, $result->execTime);
        self::assertSame(0, $result->affectedRows);
        self::assertCount(1, $result->columns);
        self::assertInstanceOf(SqlColumn::class, $result->columns[0]);
        self::assertSame('value', $result->columns[0]->name);
        self::assertSame('TEXT', $result->columns[0]->type);
        self::assertTrue($result->columns[0]->nullable);
        self::assertSame([['1', null, '2']], $result->rows);
        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/api/sql', $request->path());
        self::assertSame('1', $request->queryParam('x'));
        self::assertSame('yes', $request->header('X-SQL'));
        $body = $request->json();
        self::assertIsArray($body);
        self::assertSame('SELECT 1 AS value', $body['query']);
    }

    public function testSqlExecuteDecodesWriteResultAndMapsErrors(): void
    {
        $this->transport->enqueue([
            'execTime' => 1,
            'affectedRows' => 2,
            'columns' => [],
            'rows' => [],
        ]);
        $result = $this->client->sql->run('DELETE FROM demo');
        self::assertSame(1, $result->execTime);
        self::assertSame(2, $result->affectedRows);
        self::assertSame([], $result->columns);
        self::assertSame([], $result->rows);

        $this->transport->enqueue([
            'status' => 400,
            'message' => "Failed to execute query. Raw error:\nSQL logic error",
            'data' => [],
        ], 400);
        try {
            $this->client->sql->execute('SELECT * FROM missing');
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(400, $error->status);
            self::assertStringContainsString('SQL logic error', $error->getMessage());
        }
    }
}
