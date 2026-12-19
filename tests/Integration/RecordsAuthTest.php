<?php

declare(strict_types=1);

namespace Coronet\Tests\Integration;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\FileUpload;
use Coronet\Record;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class RecordsAuthTest extends TestCase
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

    public function testRecordsAndAuthWorkAgainstCoronet(): void
    {
        $url = getenv('CORONET_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('CORONET_URL is not set');
        }
        $this->runRecordsAuthScenario($url);
    }

    public function testRecordsAndAuthWorkAgainstPocketBase(): void
    {
        $url = getenv('POCKETBASE_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('POCKETBASE_URL is not set');
        }
        $this->runRecordsAuthScenario($url);
    }

    public function testAnonymousAuthWorksAgainstCoronet(): void
    {
        $url = getenv('CORONET_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('CORONET_URL is not set');
        }
        $this->runAnonymousScenario($url);
    }

    private function loginSuperuser(string $url): Client
    {
        $client = new Client($url);
        $auth = $client->collection('_superusers')->authWithPassword($this->adminEmail, $this->adminPassword);
        self::assertNotSame('', $auth->token, 'superuser token should not be empty');
        self::assertSame('_superusers', $auth->record->collectionName);
        self::assertSame($auth->token, $client->authStore->token());
        self::assertTrue($client->authStore->isSuperuser(), 'authStore should report superuser');
        self::assertTrue($client->authStore->isValid(), 'superuser token should be valid');

        return $client;
    }

    private function runRecordsAuthScenario(string $baseUrl): void
    {
        $admin = $this->loginSuperuser($baseUrl);
        $suffix = substr(str_replace('.', '', (string) microtime(true)), -8);
        $collectionName = 'sdk_it_items_' . $suffix;
        $userEmail = 'sdk_it_user_' . $suffix . '@example.com';
        $userPassword = 'sdk-password-123';
        $createdUserId = null;

        try {
            $collectionResponse = $admin->send('/api/collections', [
                'method' => 'POST',
                'body' => [
                    'name' => $collectionName,
                    'type' => 'base',
                    'listRule' => '',
                    'viewRule' => '',
                    'createRule' => '',
                    'updateRule' => '',
                    'deleteRule' => '',
                    'fields' => [
                        ['name' => 'title', 'type' => 'text', 'required' => true],
                        ['name' => 'count', 'type' => 'number'],
                        ['name' => 'active', 'type' => 'bool'],
                        ['name' => 'meta', 'type' => 'json'],
                        ['name' => 'doc', 'type' => 'file', 'maxSelect' => 1, 'maxSize' => 100000],
                    ],
                ],
            ]);
            self::assertIsArray($collectionResponse);
            self::assertSame($collectionName, $collectionResponse['name']);
            self::assertIsArray($collectionResponse['fields']);
            self::assertNotEmpty($collectionResponse['fields']);

            $service = $admin->collection($collectionName);

            // CRUD + filter/sort/fields
            $alpha = $service->create(['title' => 'alpha', 'count' => 1, 'active' => true]);
            $beta = $service->create(['title' => 'beta', 'count' => 2, 'active' => false]);
            $gamma = $service->create(['title' => 'gamma', 'count' => 3, 'active' => true]);
            self::assertNotSame('', $alpha->id);
            self::assertNotSame('', $beta->id);
            self::assertNotSame('', $gamma->id);
            self::assertSame('alpha', $alpha->get('title'));
            self::assertSame(1, $alpha->get('count'));
            self::assertTrue($alpha->get('active'));

            $filter = $admin->filter('count >= {:n} && title ~ {:q}', ['n' => 2, 'q' => 'a']);
            $list = $service->getList(1, 2, [
                'filter' => $filter,
                'sort' => '-count',
                'fields' => 'id,title,count',
            ]);
            self::assertSame(2, $list->totalItems);
            self::assertSame(1, $list->totalPages);
            self::assertCount(2, $list->items);
            self::assertSame(['gamma', 'beta'], array_map(static fn (Record $r): mixed => $r->get('title'), $list->items));
            self::assertArrayNotHasKey('active', $list->items[0]->toArray(), 'fields picker should exclude active');

            $full = $service->getFullList(['sort' => 'count'], 2);
            self::assertSame(['alpha', 'beta', 'gamma'], array_map(static fn (Record $r): mixed => $r->get('title'), $full));

            $first = $service->getFirstListItem($admin->filter('title = {:t}', ['t' => 'beta']));
            self::assertSame($beta->id, $first->id);
            try {
                $service->getFirstListItem($admin->filter('title = {:t}', ['t' => 'does-not-exist']));
                self::fail('expected 404 for missing getFirstListItem');
            } catch (ClientResponseError $error) {
                self::assertSame(404, $error->status);
            }

            $fetched = $service->getOne($alpha->id);
            self::assertSame('alpha', $fetched->get('title'));
            self::assertSame(3, $service->getOne($gamma->id)->get('count'));

            $updated = $service->update($alpha->id, ['title' => 'alpha updated', 'count' => 10]);
            self::assertSame('alpha updated', $updated->get('title'));
            self::assertSame(10, $updated->get('count'));
            self::assertSame('alpha updated', $service->getOne($alpha->id)->get('title'));

            self::assertTrue($service->delete($beta->id));
            try {
                $service->getOne($beta->id);
                self::fail('expected 404 after delete');
            } catch (ClientResponseError $error) {
                self::assertSame(404, $error->status);
            }

            // Multipart upload with plain fields + @jsonPayload for non-string values
            $fileRecord = $service->create([
                'title' => 'file record',
                'count' => 5,
                'meta' => ['a' => 1, 'tags' => ['x', 'y']],
                'doc' => new FileUpload(
                    contents: 'hello upload',
                    filename: 'hello.txt',
                    contentType: 'text/plain',
                ),
            ]);
            self::assertSame('file record', $fileRecord->get('title'));
            self::assertSame(5, $fileRecord->get('count'));
            $storedFilename = $fileRecord->get('doc');
            self::assertIsString($storedFilename);
            self::assertStringEndsWith('.txt', $storedFilename);
            self::assertStringContainsString('hello', $storedFilename);
            $meta = $fileRecord->get('meta');
            self::assertIsArray($meta);
            self::assertSame(1, $meta['a']);
            self::assertSame(['x', 'y'], $meta['tags']);

            // Users auth flow
            $methods = $admin->collection('users')->listAuthMethods();
            self::assertTrue($methods['password']['enabled'], 'users password auth should be enabled');
            self::assertContains('email', $methods['password']['identityFields']);
            self::assertArrayHasKey('oauth2', $methods);
            self::assertArrayHasKey('mfa', $methods);
            self::assertArrayHasKey('otp', $methods);

            $createdUser = $admin->collection('users')->create([
                'email' => $userEmail,
                'password' => $userPassword,
                'passwordConfirm' => $userPassword,
                'name' => 'SDK User',
            ]);
            $createdUserId = $createdUser->id;
            self::assertSame($userEmail, $createdUser->get('email'));
            self::assertSame('SDK User', $createdUser->get('name'));

            $userClient = new Client($baseUrl);
            $auth = $userClient->collection('users')->authWithPassword($userEmail, $userPassword);
            self::assertSame($createdUser->id, $auth->record->id);
            self::assertSame('users', $auth->record->collectionName);
            self::assertSame($auth->token, $userClient->authStore->token());
            self::assertSame($createdUser->id, $userClient->authStore->record()?->id);
            self::assertTrue($userClient->authStore->isValid());
            self::assertFalse($userClient->authStore->isSuperuser());

            try {
                (new Client($baseUrl))->collection('users')->authWithPassword($userEmail, 'wrong-password');
                self::fail('expected failed auth');
            } catch (ClientResponseError $error) {
                self::assertSame(400, $error->status);
                self::assertSame('Failed to authenticate.', $error->getMessage());
            }

            $refreshed = $userClient->collection('users')->authRefresh();
            self::assertNotSame('', $refreshed->token);
            self::assertSame($createdUser->id, $refreshed->record->id);
            self::assertSame($refreshed->token, $userClient->authStore->token());

            $renamed = $userClient->collection('users')->update($createdUser->id, ['name' => 'Renamed User']);
            self::assertSame('Renamed User', $renamed->get('name'));
            self::assertSame('Renamed User', $userClient->authStore->record()?->get('name'));
            self::assertSame($refreshed->token, $userClient->authStore->token());

            // Impersonate
            $impersonated = $admin->collection('users')->impersonate($createdUser->id, 0);
            $impersonatedRecord = $impersonated->authStore->record();
            self::assertNotNull($impersonatedRecord);
            self::assertSame($createdUser->id, $impersonatedRecord->id);
            self::assertNotSame('', $impersonated->authStore->token());
            self::assertSame($createdUser->id, $impersonated->collection('users')->getOne($createdUser->id)->id);
            $impersonatedRefresh = $impersonated->collection('users')->authRefresh();
            self::assertSame($impersonated->authStore->token(), $impersonatedRefresh->token);
        } finally {
            try {
                $admin->send('/api/collections/' . rawurlencode($collectionName), ['method' => 'DELETE']);
            } catch (\Throwable) {
                // best-effort cleanup
            }
            if (is_string($createdUserId)) {
                try {
                    $admin->collection('users')->delete($createdUserId);
                } catch (\Throwable) {
                    // best-effort cleanup
                }
            }
        }
    }

    private function runAnonymousScenario(string $baseUrl): void
    {
        $admin = $this->loginSuperuser($baseUrl);
        $suffix = substr(str_replace('.', '', (string) microtime(true)), -8);
        $upgradedEmail = 'sdk_it_upgraded_' . $suffix . '@example.com';
        $password = 'sdk-anon-pass-123';

        // The integration script starts Coronet with --anonymousAuth=users.
        $targetCollection = 'users';

        $guest = new Client($baseUrl);
        $service = $guest->collection($targetCollection);
        $anon = $service->authAnonymous();
        self::assertNotSame('', $anon->token, 'anonymous token should not be empty');
        self::assertNotSame('', $anon->record->id, 'anonymous record id should not be empty');
        self::assertTrue($anon->record->get('anonymous'), 'anonymous flag should be true');
        self::assertSame('', $anon->record->get('email', ''));
        self::assertSame($anon->token, $guest->authStore->token());
        self::assertSame($anon->record->id, $guest->authStore->record()?->id);
        self::assertTrue($guest->authStore->isValid());

        $own = $service->getOne($anon->record->id);
        self::assertSame($anon->record->id, $own->id);
        self::assertTrue($own->get('anonymous'));

        $oldToken = $anon->token;
        $upgraded = $service->upgradeAnonymous($upgradedEmail, $password, $password);
        self::assertNotSame('', $upgraded->token);
        self::assertNotSame($oldToken, $upgraded->token, 'upgrade should rotate the token');
        self::assertSame($anon->record->id, $upgraded->record->id);
        self::assertFalse($upgraded->record->get('anonymous'));
        self::assertSame($upgradedEmail, $upgraded->record->get('email'));
        self::assertSame($upgraded->token, $guest->authStore->token());
        self::assertSame($upgraded->record->id, $guest->authStore->record()?->id);

        // Old anonymous token is no longer accepted
        $oldClient = new Client($baseUrl);
        try {
            $oldClient->send(
                '/api/collections/' . $targetCollection . '/records/' . $anon->record->id,
                ['headers' => ['Authorization' => $oldToken]],
            );
            self::fail('old anonymous token should be rejected');
        } catch (ClientResponseError $error) {
            self::assertSame(401, $error->status);
        }
        try {
            $oldClient->send(
                '/api/collections/' . $targetCollection . '/auth-refresh',
                ['method' => 'POST', 'headers' => ['Authorization' => $oldToken]],
            );
            self::fail('old anonymous token refresh should be rejected');
        } catch (ClientResponseError $error) {
            self::assertSame(401, $error->status);
        }

        // Upgraded account can sign in with password
        $passwordClient = new Client($baseUrl);
        $signedIn = $passwordClient->collection($targetCollection)->authWithPassword($upgradedEmail, $password);
        self::assertSame($anon->record->id, $signedIn->record->id);
        self::assertFalse($signedIn->record->get('anonymous'));
        self::assertSame($signedIn->token, $passwordClient->authStore->token());

        // Clean up the upgraded user via superuser
        try {
            $admin->collection($targetCollection)->delete($anon->record->id);
        } catch (\Throwable) {
            // best-effort cleanup
        }
    }
}
