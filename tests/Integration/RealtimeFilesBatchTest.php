<?php

declare(strict_types=1);

namespace Coronet\Tests\Integration;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\FileUpload;
use Coronet\HttpRequest;
use Coronet\HttpResponse;
use Coronet\Record;
use Coronet\Services\RecordService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[Group('integration')]
final class RealtimeFilesBatchTest extends TestCase
{
    private string $adminEmail;

    private string $adminPassword;

    protected function setUp(): void
    {
        $email = getenv('CORONET_ADMIN_EMAIL');
        $password = getenv('CORONET_ADMIN_PASSWORD');
        $this->adminEmail = is_string($email) && $email !== '' ? $email : 'admin@example.com';
        $this->adminPassword = is_string($password) && $password !== '' ? $password : '1234567890';
    }

    public function testFilesRealtimeAndBatchWorkAgainstCoronet(): void
    {
        $url = getenv('CORONET_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('CORONET_URL is not set');
        }
        $this->runScenario($url);
    }

    public function testFilesRealtimeAndBatchWorkAgainstPocketBase(): void
    {
        $url = getenv('POCKETBASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('POCKETBASE_URL is not set');
        }
        $this->runScenario($url);
    }

    private function loginSuperuser(string $url): Client
    {
        $client = new Client($url);
        $auth = $client->collection('_superusers')->authWithPassword($this->adminEmail, $this->adminPassword);
        self::assertNotSame('', $auth->token, 'superuser token should not be empty');
        self::assertTrue($client->authStore->isSuperuser(), 'authStore should report superuser');

        return $client;
    }

    private function runScenario(string $baseUrl): void
    {
        $admin = $this->loginSuperuser($baseUrl);
        $suffix = substr(str_replace('.', '', (string) microtime(true)), -8);
        $collectionName = 'sdk_it_rt_files_batch_' . $suffix;

        try {
            $response = $admin->send('/api/collections', [
                'method' => 'POST',
                'body' => [
                    'name' => $collectionName,
                    'type' => 'base',
                    'listRule' => '',
                    'viewRule' => "@request.auth.id != ''",
                    'createRule' => '',
                    'updateRule' => '',
                    'deleteRule' => '',
                    'fields' => [
                        ['name' => 'title', 'type' => 'text', 'required' => true],
                        ['name' => 'count', 'type' => 'number'],
                        ['name' => 'doc', 'type' => 'file', 'maxSelect' => 1, 'maxSize' => 100000],
                        [
                            'name' => 'secret',
                            'type' => 'file',
                            'maxSelect' => 1,
                            'maxSize' => 100000,
                            'protected' => true,
                        ],
                    ],
                ],
            ]);
            self::assertIsArray($response);
            self::assertSame($collectionName, $response['name']);

            $service = $admin->collection($collectionName);

            $this->runFilesScenario($admin, $service);
            $this->runBatchScenario($admin, $service, $collectionName);
            $this->runRealtimeScenario($admin, $service, $baseUrl, $collectionName);
        } finally {
            try {
                $admin->send('/api/collections/' . rawurlencode($collectionName), ['method' => 'DELETE']);
            } catch (\Throwable) {
                // best-effort cleanup
            }
        }
    }

    private function runFilesScenario(Client $admin, RecordService $service): void
    {
        $record = $service->create([
            'title' => 'files record',
            'count' => 1,
            'doc' => new FileUpload(contents: 'hello file', filename: 'hello.txt', contentType: 'text/plain'),
            'secret' => new FileUpload(contents: 'top secret', filename: 'secret.txt', contentType: 'text/plain'),
        ]);
        $docFilename = $record->get('doc');
        $secretFilename = $record->get('secret');
        self::assertIsString($docFilename);
        self::assertIsString($secretFilename);
        self::assertStringEndsWith('.txt', $docFilename);
        self::assertStringEndsWith('.txt', $secretFilename);

        $publicUrl = $admin->files->getURL($record, $docFilename);
        self::assertStringStartsWith($admin->baseURL, $publicUrl);
        $publicResponse = $this->fetch($admin, $publicUrl);
        self::assertSame(200, $publicResponse->status);
        self::assertSame('hello file', $publicResponse->body);

        $thumbUrl = $admin->files->getURL($record, $docFilename, ['thumb' => '100x100', 'download' => true]);
        self::assertStringContainsString('thumb=100x100', $thumbUrl);
        self::assertStringContainsString('download=true', $thumbUrl);

        $fileToken = $admin->files->getToken();
        self::assertNotSame('', $fileToken, 'file token should not be empty');
        $protectedUrl = $admin->files->getURL($record, $secretFilename, ['token' => $fileToken]);
        self::assertStringContainsString('token=', $protectedUrl);
        $protectedResponse = $this->fetch($admin, $protectedUrl);
        self::assertSame(200, $protectedResponse->status);
        self::assertSame('top secret', $protectedResponse->body);

        $missingTokenResponse = $this->fetch($admin, $admin->files->getURL($record, $secretFilename));
        self::assertSame(404, $missingTokenResponse->status);
    }

    private function fetch(Client $client, string $url): HttpResponse
    {
        return $client->transport->send(new HttpRequest('GET', $url));
    }

    private function runBatchScenario(Client $admin, RecordService $service, string $collectionName): void
    {
        $admin->send('/api/settings', [
            'method' => 'PATCH',
            'body' => ['batch' => ['enabled' => true]],
        ]);

        $toUpdate = $service->create(['title' => 'before batch', 'count' => 1]);
        $toUpsert = $service->create(['title' => 'upsert before', 'count' => 2]);
        $toDelete = $service->create(['title' => 'delete me', 'count' => 3]);

        $batch = $admin->createBatch();
        $batch->collection($collectionName)->create(['title' => 'batch created', 'count' => 10]);
        $batch->collection($collectionName)->create([
            'title' => 'batch file',
            'count' => 11,
            'doc' => new FileUpload(contents: 'batch bytes', filename: 'batch.txt', contentType: 'text/plain'),
        ]);
        $batch->collection($collectionName)->update($toUpdate->id, ['title' => 'batch updated', 'count' => 7]);
        $batch->collection($collectionName)->upsert([
            'id' => $toUpsert->id,
            'title' => 'batch upserted',
            'count' => 8,
        ]);
        $batch->collection($collectionName)->delete($toDelete->id);

        $results = $batch->send();
        self::assertCount(5, $results);
        self::assertSame(200, $results[0]->status);
        $createdBody = $results[0]->body;
        self::assertIsArray($createdBody);
        self::assertSame('batch created', $createdBody['title']);
        $createdId = $createdBody['id'];
        self::assertIsString($createdId);
        self::assertNotSame('', $createdId);

        self::assertSame(200, $results[1]->status);
        $fileBody = $results[1]->body;
        self::assertIsArray($fileBody);
        self::assertSame('batch file', $fileBody['title']);
        $batchFileDoc = $fileBody['doc'];
        self::assertIsString($batchFileDoc);
        self::assertStringEndsWith('.txt', $batchFileDoc);
        self::assertStringContainsString('batch', $batchFileDoc);

        self::assertSame(200, $results[2]->status);
        $updatedBody = $results[2]->body;
        self::assertIsArray($updatedBody);
        self::assertSame($toUpdate->id, $updatedBody['id']);
        self::assertSame('batch updated', $updatedBody['title']);
        self::assertEquals(7, $updatedBody['count']);

        self::assertSame(200, $results[3]->status);
        $upsertedBody = $results[3]->body;
        self::assertIsArray($upsertedBody);
        self::assertSame($toUpsert->id, $upsertedBody['id']);
        self::assertSame('batch upserted', $upsertedBody['title']);

        self::assertSame(204, $results[4]->status);
        self::assertNull($results[4]->body);

        $fetchedCreated = $service->getOne($createdId);
        self::assertSame('batch created', $fetchedCreated->get('title'));
        self::assertEquals(10, $fetchedCreated->get('count'));
        self::assertSame('batch updated', $service->getOne($toUpdate->id)->get('title'));
        self::assertEquals(7, $service->getOne($toUpdate->id)->get('count'));
        self::assertSame('batch upserted', $service->getOne($toUpsert->id)->get('title'));
        self::assertEquals(8, $service->getOne($toUpsert->id)->get('count'));
        try {
            $service->getOne($toDelete->id);
            self::fail('batch delete should have removed the record');
        } catch (ClientResponseError $error) {
            self::assertSame(404, $error->status);
        }

        $failingBatch = $admin->createBatch();
        $failingBatch->collection($collectionName)->create(['title' => 'will rollback', 'count' => 99]);
        $failingBatch->collection($collectionName)->create(['count' => 100]);
        try {
            $failingBatch->send();
            self::fail('expected batch error');
        } catch (ClientResponseError $error) {
            self::assertSame(400, $error->status);
            self::assertSame('Batch transaction failed.', $error->getMessage());
        }
        $afterRollback = $service->getFullList([
            'filter' => $admin->filter('title = {:t}', ['t' => 'will rollback']),
        ]);
        self::assertSame([], $afterRollback, 'rolled back batch create should not exist');
    }

    private function runRealtimeScenario(
        Client $admin,
        RecordService $service,
        string $baseUrl,
        string $collectionName,
    ): void {
        $events = [];
        $disconnected = [];
        $admin->realtime->onDisconnect = static function (array $active) use (&$disconnected): void {
            $disconnected[] = $active;
        };

        $unsubscribe = $service->subscribe('*', static function (array $event) use (&$events): void {
            $events[] = $event;
        });

        $createdId = null;
        $triggered = false;
        $connectedClientId = '';
        try {
            $admin->realtime->listen(
                15.0,
                function () use (
                    &$triggered,
                    &$createdId,
                    &$events,
                    &$connectedClientId,
                    $admin,
                    $baseUrl,
                    $collectionName,
                ): bool {
                    if ($connectedClientId === '') {
                        $connectedClientId = $admin->realtime->clientId;
                    }
                    if (!$triggered) {
                        $triggered = true;
                        $createdId = $this->createRecordInChildProcess(
                            $baseUrl,
                            $collectionName,
                            'realtime create',
                            1,
                        );

                        return false;
                    }
                    foreach ($events as $event) {
                        $action = $event['action'] ?? null;
                        $record = $event['record'] ?? null;
                        $recordId = is_array($record) ? ($record['id'] ?? null) : null;
                        if ($action === 'create' && $recordId === $createdId) {
                            return true;
                        }
                    }

                    return false;
                },
            );
        } finally {
            $unsubscribe();
        }

        self::assertNotSame('', $connectedClientId, 'realtime clientId should be set after PB_CONNECT');
        self::assertNotNull($createdId);
        $matched = null;
        foreach ($events as $event) {
            $action = $event['action'] ?? null;
            $record = $event['record'] ?? null;
            $recordId = is_array($record) ? ($record['id'] ?? null) : null;
            if ($action === 'create' && $recordId === $createdId) {
                $matched = $event;
                break;
            }
        }
        self::assertNotNull($matched, 'realtime create event should arrive');
        self::assertSame('realtime create', $matched['record']['title']);
        self::assertEquals(1, $matched['record']['count']);
        self::assertFalse($admin->realtime->isConnected());
        self::assertNotEmpty($disconnected);
        self::assertSame([$collectionName . '/*'], $disconnected[count($disconnected) - 1]);
    }

    private function createRecordInChildProcess(
        string $baseUrl,
        string $collection,
        string $title,
        int $count,
    ): string {
        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        if ($autoload === false) {
            throw new RuntimeException('vendor/autoload.php not found');
        }
        $code = <<<'PHP'
require $argv[1];
$client = new Coronet\Client($argv[2]);
$record = $client->collection($argv[3])->create(['title' => $argv[4], 'count' => (int) $argv[5]]);
echo $record->id;
PHP;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open(
            [PHP_BINARY, '-r', $code, $autoload, $baseUrl, $collection, $title, (string) $count],
            $descriptors,
            $pipes,
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('failed to start child process');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        if ($exit !== 0 || !is_string($stdout) || trim($stdout) === '') {
            throw new RuntimeException(
                'child process failed (exit ' . $exit . '): ' . (is_string($stderr) ? $stderr : ''),
            );
        }

        return trim($stdout);
    }
}
