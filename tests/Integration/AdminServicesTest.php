<?php

declare(strict_types=1);

namespace Coronet\Tests\Integration;

use Coronet\BackupFileInfo;
use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\Collection;
use Coronet\CronJob;
use Coronet\FileUpload;
use Coronet\HealthCheck;
use Coronet\HourlyStats;
use Coronet\HttpRequest;
use Coronet\LogEntry;
use Coronet\SqlResult;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class AdminServicesTest extends TestCase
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

    public function testAdminServicesWorkAgainstCoronet(): void
    {
        $url = getenv('CORONET_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('CORONET_URL is not set');
        }
        $this->runAdminScenario($url);
    }

    public function testAdminServicesWorkAgainstPocketBase(): void
    {
        $url = getenv('POCKETBASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('POCKETBASE_URL is not set');
        }
        $this->runAdminScenario($url);
    }

    public function testSqlWorksAgainstCoronet(): void
    {
        $url = getenv('CORONET_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('CORONET_URL is not set');
        }
        $this->runSqlScenario($url);
    }

    public function testSqlWorksAgainstPocketBase(): void
    {
        $url = getenv('POCKETBASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('POCKETBASE_URL is not set');
        }
        $this->runSqlScenario($url);
    }

    private function loginSuperuser(string $url): Client
    {
        $client = new Client($url);
        $auth = $client->collection('_superusers')->authWithPassword($this->adminEmail, $this->adminPassword);
        self::assertNotSame('', $auth->token, 'superuser token should not be empty');
        self::assertSame('_superusers', $auth->record->collectionName);
        self::assertTrue($client->authStore->isSuperuser(), 'authStore should report superuser');

        return $client;
    }

    private function runAdminScenario(string $baseUrl): void
    {
        $admin = $this->loginSuperuser($baseUrl);
        $suffix = substr(str_replace('.', '', (string) microtime(true)), -8);

        // --------------------------------------------------------------
        // Health (guest + superuser)
        $guest = new Client($baseUrl);
        $guestHealth = $guest->health->check();
        self::assertInstanceOf(HealthCheck::class, $guestHealth);
        self::assertSame(200, $guestHealth->code);
        self::assertNotSame('', $guestHealth->message);
        $adminHealth = $admin->health->check();
        self::assertSame(200, $adminHealth->code);
        self::assertNotSame('', $adminHealth->message);

        // --------------------------------------------------------------
        // Collections: scaffolds, list, CRUD, truncate, import
        $scaffolds = $admin->collections->getScaffolds();
        self::assertArrayHasKey('base', $scaffolds);
        self::assertArrayHasKey('auth', $scaffolds);
        self::assertArrayHasKey('view', $scaffolds);
        self::assertInstanceOf(Collection::class, $scaffolds['base']);
        self::assertSame('base', $scaffolds['base']->type);

        $collectionPage = $admin->collections->getList(1, 100, ['sort' => 'name']);
        self::assertGreaterThan(0, $collectionPage->perPage);
        $names = array_map(static fn (Collection $c): string => (string) $c->name, $collectionPage->items);
        self::assertContains('_superusers', $names, 'default collections should include _superusers');
        $allCollections = $admin->collections->getFullList([], 100);
        $allNames = array_map(static fn (Collection $c): string => (string) $c->name, $allCollections);
        self::assertContains('_superusers', $allNames);

        $collectionName = 'sdk_it_col_' . $suffix;
        $importName = 'sdk_it_import_' . $suffix;
        $createdCollection = $admin->collections->create([
            'name' => $collectionName,
            'type' => 'base',
            'fields' => [
                ['name' => 'title', 'type' => 'text'],
            ],
        ]);
        try {
            self::assertSame($collectionName, $createdCollection->name);
            self::assertSame('base', $createdCollection->type);
            self::assertNotSame('', $createdCollection->id);
            self::assertSame($collectionName, $admin->collections->getOne($createdCollection->id)->name);

            $updatedCollection = $admin->collections->update($createdCollection->id, ['listRule' => '']);
            self::assertSame('', $updatedCollection->listRule);

            $recordService = $admin->collection($collectionName);
            $record = $recordService->create(['title' => 'to truncate']);
            self::assertNotSame('', $record->id);
            self::assertSame(1, $recordService->getList()->totalItems);
            self::assertTrue($admin->collections->truncate($collectionName));
            self::assertSame(0, $recordService->getList()->totalItems);
        } finally {
            try {
                $admin->collections->delete($createdCollection->id);
            } catch (\Throwable) {
                // best-effort cleanup
            }
        }

        try {
            $imported = $admin->collections->import([
                [
                    'name' => $importName,
                    'type' => 'base',
                    'fields' => [
                        ['name' => 'title', 'type' => 'text'],
                    ],
                ],
            ], false);
            self::assertTrue($imported);
            self::assertSame($importName, $admin->collections->getOne($importName)->name);
        } finally {
            try {
                $admin->collections->delete($importName);
            } catch (\Throwable) {
                // best-effort cleanup
            }
        }

        // --------------------------------------------------------------
        // Settings: get, partial update round trip, restore
        $allSettings = $admin->settings->getAll();
        self::assertArrayHasKey('meta', $allSettings);
        $originalAppName = isset($allSettings['meta']['appName']) && is_string($allSettings['meta']['appName'])
            ? $allSettings['meta']['appName']
            : 'Acme';
        $newAppName = 'SDK IT ' . $suffix;
        try {
            $updatedSettings = $admin->settings->update([
                'meta' => ['appName' => $newAppName],
            ]);
            self::assertSame($newAppName, $updatedSettings['meta']['appName']);
            self::assertSame($newAppName, $admin->settings->getAll()['meta']['appName']);
        } finally {
            try {
                $admin->settings->update([
                    'meta' => ['appName' => $originalAppName],
                ]);
            } catch (\Throwable) {
                // best-effort restore
            }
        }

        // --------------------------------------------------------------
        // Logs: list, getOne, stats (logs are flushed asynchronously)
        $logDeadline = microtime(true) + 10;
        $logs = $admin->logs->getList(1, 10, ['sort' => '-created']);
        while (count($logs->items) === 0 && microtime(true) < $logDeadline) {
            usleep(250_000);
            $logs = $admin->logs->getList(1, 10, ['sort' => '-created']);
        }
        self::assertGreaterThan(0, count($logs->items), 'expected request logs to be recorded');
        $firstLog = $logs->items[0];
        self::assertInstanceOf(LogEntry::class, $firstLog);
        self::assertNotSame('', $firstLog->id);
        $fetchedLog = $admin->logs->getOne($firstLog->id);
        self::assertSame($firstLog->id, $fetchedLog->id);
        self::assertNotSame('', $fetchedLog->message);
        $stats = $admin->logs->getStats();
        self::assertGreaterThan(0, count($stats), 'log stats should not be empty when logs exist');
        $total = 0;
        foreach ($stats as $stat) {
            self::assertInstanceOf(HourlyStats::class, $stat);
            $total += (int) $stat->total;
        }
        self::assertGreaterThanOrEqual(1, $total);

        // --------------------------------------------------------------
        // Backups: upload, list, download URL with file token, create, delete, missing restore
        $uploadName = 'sdk_it_upload_' . $suffix . '.zip';
        $backupName = 'sdk_it_backup_' . $suffix . '.zip';
        $emptyZip = "\x50\x4B\x05\x06" . str_repeat("\x00", 18);
        try {
            self::assertTrue($admin->backups->upload(new FileUpload(
                contents: $emptyZip,
                filename: $uploadName,
                contentType: 'application/zip',
            )));
            $afterUpload = $admin->backups->getFullList();
            $matched = array_values(array_filter(
                $afterUpload,
                static fn (BackupFileInfo $b): bool => (string) $b->key === $uploadName,
            ));
            self::assertCount(1, $matched, 'uploaded backup should be listed');
            self::assertGreaterThan(0, (int) $matched[0]->size);
            self::assertNotSame('', (string) $matched[0]->modified);
            self::assertTrue($admin->backups->delete($uploadName));
        } finally {
            try {
                $admin->backups->delete($uploadName);
            } catch (\Throwable) {
                // best-effort cleanup
            }
        }

        try {
            self::assertTrue($admin->backups->create($backupName));
            $list = $admin->backups->getFullList();
            $keys = array_map(static fn (BackupFileInfo $b): string => (string) $b->key, $list);
            self::assertContains($backupName, $keys, 'created backup should be listed');

            $tokenData = $admin->send('/api/files/token', ['method' => 'POST']);
            self::assertIsArray($tokenData);
            $fileToken = isset($tokenData['token']) && is_string($tokenData['token']) ? $tokenData['token'] : '';
            self::assertNotSame('', $fileToken, 'file token should not be empty');

            $downloadUrl = $admin->backups->getDownloadURL($fileToken, $backupName);
            self::assertStringContainsString('token=', $downloadUrl);
            $response = $admin->transport->send(new HttpRequest('GET', $downloadUrl, [], null, 60.0));
            self::assertSame(200, $response->status);
            self::assertNotSame('', $response->body, 'downloaded backup should not be empty');

            try {
                $admin->backups->restore('sdk_missing_' . $suffix . '.zip');
                self::fail('restoring a missing backup should fail');
            } catch (ClientResponseError $error) {
                self::assertSame(400, $error->status);
            }
        } finally {
            try {
                $admin->backups->delete($backupName);
            } catch (\Throwable) {
                // best-effort cleanup
            }
        }

        // --------------------------------------------------------------
        // Crons: list + run a safe built-in job
        $jobs = $admin->crons->getFullList();
        self::assertGreaterThan(0, count($jobs), 'cron jobs list should not be empty');
        $logsCleanup = null;
        foreach ($jobs as $job) {
            self::assertInstanceOf(CronJob::class, $job);
            if ((string) $job->id === '__pbLogsCleanup__') {
                $logsCleanup = $job;
                break;
            }
        }
        self::assertNotNull($logsCleanup, 'default cron jobs should include __pbLogsCleanup__');
        self::assertNotSame('', (string) $logsCleanup->expression);
        self::assertTrue($admin->crons->run((string) $logsCleanup->id));
    }

    private function runSqlScenario(string $baseUrl): void
    {
        $admin = $this->loginSuperuser($baseUrl);
        $guest = new Client($baseUrl);
        $suffix = substr(str_replace('.', '', (string) microtime(true)), -8);
        $tableName = 'sdk_it_sql_' . $suffix;

        try {
            $selectResult = $admin->sql->execute('SELECT 1 AS one');
        } catch (ClientResponseError $error) {
            if ($error->status === 404) {
                self::markTestSkipped('SQL API not supported by ' . $baseUrl);
            }
            throw $error;
        }
        self::assertInstanceOf(SqlResult::class, $selectResult);
        self::assertSame(0, $selectResult->affectedRows);
        self::assertNotEmpty($selectResult->columns);
        self::assertSame([['1']], $selectResult->rows);

        try {
            $admin->sql->execute('CREATE TABLE ' . $tableName . ' (id INTEGER, name TEXT)');
            $insertResult = $admin->sql->execute(
                'INSERT INTO ' . $tableName . " (id, name) VALUES (1, 'alpha')",
            );
            self::assertSame(1, $insertResult->affectedRows);
            self::assertSame([], $insertResult->columns);
            $readResult = $admin->sql->execute('SELECT id, name FROM ' . $tableName . ' ORDER BY id');
            self::assertSame([['1', 'alpha']], $readResult->rows);
            self::assertSame(
                ['id', 'name'],
                array_map(static fn ($column): string => (string) $column->name, $readResult->columns),
            );
        } finally {
            try {
                $admin->sql->execute('DROP TABLE IF EXISTS ' . $tableName);
            } catch (\Throwable) {
                // best-effort cleanup
            }
        }

        // Non-superusers are rejected by the SQL API.
        try {
            $guest->sql->execute('SELECT 1');
            self::fail('guest SQL execution should be rejected');
        } catch (ClientResponseError $error) {
            self::assertContains($error->status, [401, 403]);
        }
    }
}
