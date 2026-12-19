<?php

declare(strict_types=1);

namespace Coronet\Tests\Unit;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\FileUpload;
use Coronet\Record;
use Coronet\Services\RealtimeService;
use Coronet\Tests\Support\MockTransport;
use Coronet\Tests\Support\TestJwt;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RecordServiceTest extends TestCase
{
    private MockTransport $transport;

    private Client $client;

    protected function setUp(): void
    {
        $this->transport = new MockTransport();
        $this->client = new Client('http://example.com', transport: $this->transport);
    }

    private function recordJson(string $id = 'r1', string $extra = ''): string
    {
        return '{"id":"' . $id . '","collectionId":"c1","collectionName":"posts"' . $extra . '}';
    }

    public function testGetListBuildsQueryAndDecodesResultList(): void
    {
        $this->transport->enqueue([
            'page' => 2,
            'perPage' => 10,
            'totalItems' => 25,
            'totalPages' => 3,
            'items' => [
                ['id' => 'r1', 'collectionId' => 'c1', 'collectionName' => 'posts', 'title' => 'a'],
                ['id' => 'r2', 'collectionId' => 'c1', 'collectionName' => 'posts', 'title' => 'b'],
            ],
        ]);
        $result = $this->client->collection('posts')->getList(2, 10, [
            'filter' => "title ~ 'a'",
            'sort' => '-count',
            'expand' => 'owner',
            'fields' => 'id,title',
            'skipTotal' => true,
            'query' => ['extra' => 'yes'],
            'headers' => ['X-Test' => '1'],
        ]);
        self::assertSame(2, $result->page);
        self::assertSame(10, $result->perPage);
        self::assertSame(25, $result->totalItems);
        self::assertSame(3, $result->totalPages);
        self::assertCount(2, $result);
        self::assertSame(['r1', 'r2'], array_map(static fn (Record $r): string => $r->id, $result->items));
        self::assertSame('a', $result->items[0]->get('title'));
        $request = $this->transport->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/api/collections/posts/records', $request->path());
        self::assertSame('2', $request->queryParam('page'));
        self::assertSame('10', $request->queryParam('perPage'));
        self::assertSame("title ~ 'a'", $request->queryParam('filter'));
        self::assertSame('-count', $request->queryParam('sort'));
        self::assertSame('owner', $request->queryParam('expand'));
        self::assertSame('id,title', $request->queryParam('fields'));
        self::assertSame('1', $request->queryParam('skipTotal'));
        self::assertSame('yes', $request->queryParam('extra'));
        self::assertSame('1', $request->header('X-Test'));
    }

    public function testGetFullListPaginatesWithSkipTotal(): void
    {
        $this->transport->enqueue([
            'page' => 1,
            'perPage' => 2,
            'totalItems' => -1,
            'totalPages' => -1,
            'items' => [['id' => 'a'], ['id' => 'b']],
        ]);
        $this->transport->enqueue([
            'page' => 2,
            'perPage' => 2,
            'totalItems' => -1,
            'totalPages' => -1,
            'items' => [['id' => 'c']],
        ]);
        $items = $this->client->collection('posts')->getFullList(['filter' => 'x=1'], 2);
        self::assertSame(['a', 'b', 'c'], array_map(static fn (Record $r): string => $r->id, $items));
        $r1 = $this->transport->request(0);
        $r2 = $this->transport->request(1);
        self::assertSame('1', $r1->queryParam('page'));
        self::assertSame('2', $r1->queryParam('perPage'));
        self::assertSame('1', $r1->queryParam('skipTotal'));
        self::assertSame('x=1', $r1->queryParam('filter'));
        self::assertSame('2', $r2->queryParam('page'));
        self::assertSame('2', $r2->queryParam('perPage'));
    }

    public function testGetFullListHonorsBatchOption(): void
    {
        $this->transport->enqueue(['page' => 1, 'perPage' => 1, 'items' => [['id' => 'a']]]);
        $this->transport->enqueue(['page' => 2, 'perPage' => 1, 'items' => []]);
        $items = $this->client->collection('posts')->getFullList(['batch' => 1]);
        self::assertSame(['a'], array_map(static fn (Record $r): string => $r->id, $items));
        self::assertSame('1', $this->transport->request(0)->queryParam('perPage'));
        self::assertSame('2', $this->transport->request(1)->queryParam('page'));
    }

    public function testGetFirstListItemUsesFilterSkipTotalAndThrows404WhenEmpty(): void
    {
        $this->transport->enqueue([
            'page' => 1,
            'perPage' => 1,
            'items' => [['id' => 'r1', 'title' => 'one']],
        ]);
        $record = $this->client->collection('posts')->getFirstListItem("title = 'one'", ['expand' => 'owner']);
        self::assertSame('r1', $record->id);
        $request = $this->transport->lastRequest();
        self::assertSame("title = 'one'", $request->queryParam('filter'));
        self::assertSame('1', $request->queryParam('skipTotal'));
        self::assertSame('1', $request->queryParam('page'));
        self::assertSame('1', $request->queryParam('perPage'));
        self::assertSame('owner', $request->queryParam('expand'));

        $this->transport->enqueue(['page' => 1, 'perPage' => 1, 'items' => []]);
        try {
            $this->client->collection('posts')->getFirstListItem("title = 'missing'");
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(404, $error->status);
            self::assertSame("The requested resource wasn't found.", $error->getMessage());
            self::assertSame(404, $error->response['code']);
        }
    }

    public function testGetOneEncodesIdAndValidatesEmptyIdLocally(): void
    {
        try {
            $this->client->collection('posts')->getOne('');
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(404, $error->status);
            self::assertSame('Missing required record id.', $error->getMessage());
        }
        self::assertSame(0, $this->transport->count());

        $this->transport->enqueue($this->recordJson('r1', ',"title":"hello"'));
        $record = $this->client->collection('posts')->getOne('a b', [
            'expand' => 'owner',
            'fields' => 'id,title',
            'query' => ['q' => '1'],
        ]);
        self::assertSame('r1', $record->id);
        self::assertSame('hello', $record->get('title', ''));
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/posts/records/a%20b', $request->path());
        self::assertSame('owner', $request->queryParam('expand'));
        self::assertSame('id,title', $request->queryParam('fields'));
        self::assertSame('1', $request->queryParam('q'));
    }

    public function testCreateSendsJsonBodyAndQueryOptions(): void
    {
        $this->transport->enqueue($this->recordJson('r1', ',"title":"created"'));
        $record = $this->client->collection('posts')->create(
            ['title' => 'created', 'count' => 3],
            ['expand' => 'owner', 'fields' => 'id,title', 'query' => ['x' => 'y']],
        );
        self::assertSame('r1', $record->id);
        self::assertSame('created', $record->get('title'));
        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/api/collections/posts/records', $request->path());
        self::assertSame('owner', $request->queryParam('expand'));
        self::assertSame('id,title', $request->queryParam('fields'));
        self::assertSame('y', $request->queryParam('x'));
        $sent = $request->json();
        self::assertIsArray($sent);
        self::assertSame('created', $sent['title']);
        self::assertSame(3, $sent['count']);
    }

    public function testCreateWithFilesSendsMultipart(): void
    {
        $this->transport->enqueue($this->recordJson('r1', ',"title":"with file"'));
        $this->client->collection('posts')->create([
            'title' => 'with file',
            'doc' => new FileUpload(contents: 'abc', filename: 'f.txt', contentType: 'text/plain'),
        ]);
        $request = $this->transport->lastRequest();
        $contentType = $request->header('Content-Type');
        self::assertIsString($contentType);
        self::assertStringStartsWith('multipart/form-data; boundary=', $contentType);
        $body = $request->body ?? '';
        self::assertStringContainsString('name="title"', $body);
        self::assertStringContainsString("\r\n\r\nwith file\r\n", $body);
        self::assertStringNotContainsString('name="@jsonPayload"', $body);
        self::assertStringContainsString('name="doc"; filename="f.txt"', $body);
    }

    public function testUpdateSyncsMatchingAuthStoreRecordAndMergesExpand(): void
    {
        $token = TestJwt::future('u1', 'users');
        $this->client->authStore->save(
            $token,
            new Record([
                'id' => 'u1',
                'collectionId' => 'users',
                'collectionName' => 'users',
                'name' => 'Old',
                'email' => 'a@b.co',
                'expand' => ['other' => ['id' => 'o1']],
            ]),
        );
        $this->transport->enqueue([
            'id' => 'u1',
            'collectionId' => 'users',
            'collectionName' => 'users',
            'name' => 'New',
            'expand' => ['owner' => ['id' => 'o2']],
        ]);
        $updated = $this->client->collection('users')->update('u1', ['name' => 'New'], ['expand' => 'owner']);
        self::assertSame('New', $updated->get('name'));
        $request = $this->transport->lastRequest();
        self::assertSame('PATCH', $request->method);
        self::assertSame('/api/collections/users/records/u1', $request->path());
        self::assertSame('owner', $request->queryParam('expand'));
        self::assertSame('{"name":"New"}', $request->body);

        $stored = $this->client->authStore->record();
        self::assertNotNull($stored);
        self::assertSame($token, $this->client->authStore->token());
        self::assertSame('New', $stored->get('name'));
        self::assertSame('a@b.co', $stored->get('email'));
        self::assertSame('o1', $stored->get('expand.other.id'));
        self::assertSame('o2', $stored->get('expand.owner.id'));
    }

    public function testUpdateLeavesAuthStoreAloneForOtherCollections(): void
    {
        $token = TestJwt::future('u1', 'users');
        $this->client->authStore->save(
            $token,
            new Record([
                'id' => 'u1',
                'collectionId' => 'users',
                'collectionName' => 'users',
                'name' => 'Old',
            ]),
        );
        $this->transport->enqueue(['id' => 'u1', 'collectionId' => 'posts', 'collectionName' => 'posts', 'name' => 'Changed']);
        $this->client->collection('posts')->update('u1', ['name' => 'Changed']);
        self::assertSame('Old', $this->client->authStore->record()?->get('name'));
    }

    public function testDeleteClearsMatchingAuthStoreAndKeepsNonMatching(): void
    {
        $token = TestJwt::future('u1', 'users');
        $this->client->authStore->save(
            $token,
            new Record(['id' => 'u1', 'collectionId' => 'users', 'collectionName' => 'users']),
        );
        $this->transport->enqueue('', 204);
        self::assertTrue($this->client->collection('users')->delete('u1'));
        self::assertSame('', $this->client->authStore->token());
        self::assertNull($this->client->authStore->record());
        $request = $this->transport->lastRequest();
        self::assertSame('DELETE', $request->method);
        self::assertSame('/api/collections/users/records/u1', $request->path());

        $this->client->authStore->save($token, new Record(['id' => 'u1']));
        $this->transport->enqueue('', 204);
        self::assertTrue($this->client->collection('users')->delete('other'));
        self::assertSame($token, $this->client->authStore->token());
    }

    public function testListAuthMethodsSendsDefaultFieldsAndParsesResponse(): void
    {
        $this->transport->enqueue([
            'mfa' => ['enabled' => false, 'duration' => 0],
            'otp' => ['enabled' => true, 'duration' => 180],
            'password' => ['enabled' => true, 'identityFields' => ['email', 'username']],
            'oauth2' => ['enabled' => true, 'providers' => [[
                'name' => 'google',
                'displayName' => 'Google',
                'state' => 'st',
                'authURL' => 'https://x',
                'codeVerifier' => 'v',
                'codeChallenge' => 'c',
                'codeChallengeMethod' => 'S256',
            ]]],
        ]);
        $methods = $this->client->collection('users')->listAuthMethods();
        self::assertFalse($methods['mfa']['enabled']);
        self::assertTrue($methods['otp']['enabled']);
        self::assertSame(180, $methods['otp']['duration']);
        self::assertTrue($methods['password']['enabled']);
        self::assertSame(['email', 'username'], $methods['password']['identityFields']);
        self::assertTrue($methods['oauth2']['enabled']);
        self::assertSame('google', $methods['oauth2']['providers'][0]['name']);
        self::assertSame('https://x', $methods['oauth2']['providers'][0]['authURL']);
        $request = $this->transport->lastRequest();
        self::assertSame('GET', $request->method);
        self::assertSame('/api/collections/users/auth-methods', $request->path());
        self::assertSame('mfa,otp,password,oauth2', $request->queryParam('fields'));
    }

    public function testAuthWithPasswordPostsCredentialsAndSavesStore(): void
    {
        $token = TestJwt::future('u1', 'c1');
        $this->transport->enqueue([
            'token' => $token,
            'record' => ['id' => 'u1', 'collectionId' => 'c1', 'collectionName' => 'users', 'email' => 'a@b.co'],
        ]);
        $auth = $this->client->collection('users')->authWithPassword(
            'a@b.co',
            'password123',
            ['expand' => 'owner', 'fields' => 'id,email'],
        );
        self::assertSame($token, $auth->token);
        self::assertSame('u1', $auth->record->id);
        self::assertNull($auth->meta);
        self::assertSame($token, $this->client->authStore->token());
        self::assertSame('u1', $this->client->authStore->record()?->id);
        self::assertTrue($this->client->authStore->isValid());
        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/api/collections/users/auth-with-password', $request->path());
        self::assertSame('owner', $request->queryParam('expand'));
        self::assertSame('id,email', $request->queryParam('fields'));
        $sent = $request->json();
        self::assertIsArray($sent);
        self::assertSame('a@b.co', $sent['identity']);
        self::assertSame('password123', $sent['password']);
    }

    public function testAuthWithOAuth2CodePostsBodySavesStoreAndReturnsMeta(): void
    {
        $token = TestJwt::future('u1', 'c1');
        $this->transport->enqueue([
            'token' => $token,
            'record' => ['id' => 'u1', 'collectionId' => 'c1', 'collectionName' => 'users'],
            'meta' => ['accessToken' => 'at', 'refreshToken' => 'rt'],
        ]);
        $auth = $this->client->collection('users')->authWithOAuth2Code(
            'google',
            'code123',
            'verifier',
            'http://localhost/redirect',
            ['name' => 'OAuth User'],
        );
        self::assertSame($token, $auth->token);
        self::assertSame('at', $auth->meta['accessToken']);
        self::assertSame($token, $this->client->authStore->token());
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/users/auth-with-oauth2', $request->path());
        $sent = $request->json();
        self::assertIsArray($sent);
        self::assertSame('google', $sent['provider']);
        self::assertSame('code123', $sent['code']);
        self::assertSame('verifier', $sent['codeVerifier']);
        self::assertSame('http://localhost/redirect', $sent['redirectURL']);
        self::assertSame('OAuth User', $sent['createData']['name']);
    }

    public function testAuthRefreshPostsWithAuthTokenAndUpdatesStore(): void
    {
        $oldToken = TestJwt::future('u1', 'c1');
        $newToken = TestJwt::future('u1', 'c1', expiresInSeconds: 7200);
        $this->client->authStore->save($oldToken, new Record(['id' => 'u1']));
        $this->transport->enqueue([
            'token' => $newToken,
            'record' => ['id' => 'u1', 'collectionId' => 'c1', 'collectionName' => 'users'],
        ]);
        $auth = $this->client->collection('users')->authRefresh();
        self::assertSame($newToken, $auth->token);
        self::assertSame($newToken, $this->client->authStore->token());
        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/api/collections/users/auth-refresh', $request->path());
        self::assertSame($oldToken, $request->header('Authorization'));
        self::assertNull($request->body);
    }

    public function testPasswordResetVerificationAndEmailChangeRequests(): void
    {
        $service = $this->client->collection('users');
        $this->transport->enqueue('', 204);
        self::assertTrue($service->requestPasswordReset('a@b.co'));
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/users/request-password-reset', $request->path());
        self::assertSame('a@b.co', $request->json()['email']);

        $this->transport->enqueue('', 204);
        self::assertTrue($service->confirmPasswordReset('tok', 'pass', 'pass'));
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/users/confirm-password-reset', $request->path());
        $sent = $request->json();
        self::assertSame('tok', $sent['token']);
        self::assertSame('pass', $sent['password']);
        self::assertSame('pass', $sent['passwordConfirm']);

        $this->transport->enqueue('', 204);
        self::assertTrue($service->requestVerification('a@b.co'));
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/users/request-verification', $request->path());
        self::assertSame('a@b.co', $request->json()['email']);

        $this->transport->enqueue('', 204);
        self::assertTrue($service->requestEmailChange('new@b.co'));
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/users/request-email-change', $request->path());
        self::assertSame('new@b.co', $request->json()['newEmail']);
    }

    public function testConfirmVerificationUpdatesMatchingAuthRecordVerifiedFlag(): void
    {
        $token = TestJwt::future('u1', 'c1');
        $verification = TestJwt::fake('{"id":"u1","collectionId":"c1","type":"verification","email":"a@b.co"}');
        $this->client->authStore->save(
            $token,
            new Record([
                'id' => 'u1',
                'collectionId' => 'c1',
                'collectionName' => 'users',
                'verified' => false,
            ]),
        );
        $this->transport->enqueue('', 204);
        self::assertTrue($this->client->collection('users')->confirmVerification($verification));
        self::assertTrue($this->client->authStore->record()?->get('verified'));
        self::assertSame($token, $this->client->authStore->token());
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/users/confirm-verification', $request->path());
        self::assertSame($verification, $request->json()['token']);
    }

    public function testConfirmVerificationIgnoresNonMatchingRecords(): void
    {
        $token = TestJwt::future('u2', 'c1');
        $verification = TestJwt::fake('{"id":"u1","collectionId":"c1"}');
        $this->client->authStore->save(
            $token,
            new Record(['id' => 'u2', 'collectionId' => 'c1', 'verified' => false]),
        );
        $this->transport->enqueue('', 204);
        $this->client->collection('users')->confirmVerification($verification);
        self::assertFalse($this->client->authStore->record()?->get('verified'));
    }

    public function testConfirmEmailChangeClearsMatchingAuthStore(): void
    {
        $token = TestJwt::future('u1', 'c1');
        $change = TestJwt::fake('{"id":"u1","collectionId":"c1","type":"emailChange"}');
        $this->client->authStore->save($token, new Record(['id' => 'u1', 'collectionId' => 'c1']));
        $this->transport->enqueue('', 204);
        self::assertTrue($this->client->collection('users')->confirmEmailChange($change, 'password123'));
        self::assertSame('', $this->client->authStore->token());
        self::assertNull($this->client->authStore->record());
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/users/confirm-email-change', $request->path());
        $sent = $request->json();
        self::assertSame($change, $sent['token']);
        self::assertSame('password123', $sent['password']);
    }

    public function testRequestOtpAndAuthWithOtp(): void
    {
        $this->transport->enqueue(['otpId' => 'otp123']);
        $otp = $this->client->collection('users')->requestOTP('a@b.co');
        self::assertSame('otp123', $otp['otpId']);
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/users/request-otp', $request->path());
        self::assertSame('a@b.co', $request->json()['email']);

        $token = TestJwt::future('u1', 'c1');
        $this->transport->enqueue([
            'token' => $token,
            'record' => ['id' => 'u1', 'collectionId' => 'c1'],
        ]);
        $auth = $this->client->collection('users')->authWithOTP('otp123', '654321');
        self::assertSame($token, $auth->token);
        self::assertSame($token, $this->client->authStore->token());
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/users/auth-with-otp', $request->path());
        $sent = $request->json();
        self::assertSame('otp123', $sent['otpId']);
        self::assertSame('654321', $sent['password']);
    }

    public function testImpersonateUsesOriginalAuthHeaderAndReturnsNewClient(): void
    {
        $superToken = TestJwt::future('su1', 'pbc_3142635823');
        $userToken = TestJwt::future('u1', 'c1');
        $this->client->authStore->save($superToken, new Record(['id' => 'su1']));
        $this->transport->enqueue([
            'token' => $userToken,
            'record' => ['id' => 'u1', 'collectionId' => 'c1', 'collectionName' => 'users'],
        ]);
        $impersonated = $this->client->collection('users')->impersonate('u1', 3600);
        self::assertSame($userToken, $impersonated->authStore->token());
        self::assertSame('u1', $impersonated->authStore->record()?->id);
        self::assertSame($superToken, $this->client->authStore->token());
        self::assertSame($this->client->baseURL, $impersonated->baseURL);
        self::assertSame($this->transport, $impersonated->transport);
        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/api/collections/users/impersonate/u1', $request->path());
        self::assertSame($superToken, $request->header('Authorization'));
        self::assertSame(3600, $request->json()['duration']);
    }

    public function testAuthAnonymousAndUpgradeAnonymousSaveAuthState(): void
    {
        $anonToken = TestJwt::future('a1', 'c1');
        $this->transport->enqueue([
            'token' => $anonToken,
            'record' => ['id' => 'a1', 'collectionId' => 'c1', 'collectionName' => 'users', 'anonymous' => true],
        ]);
        $anon = $this->client->collection('users')->authAnonymous();
        self::assertSame($anonToken, $anon->token);
        self::assertTrue($anon->record->get('anonymous'));
        self::assertSame($anonToken, $this->client->authStore->token());
        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method);
        self::assertSame('/api/collections/users/auth-anonymous', $request->path());

        $upgradedToken = TestJwt::future('a1', 'c1');
        $this->transport->enqueue([
            'token' => $upgradedToken,
            'record' => [
                'id' => 'a1',
                'collectionId' => 'c1',
                'collectionName' => 'users',
                'anonymous' => false,
                'email' => 'new@b.co',
            ],
        ]);
        $upgraded = $this->client->collection('users')->upgradeAnonymous('new@b.co', 'password123', 'password123');
        self::assertSame($upgradedToken, $upgraded->token);
        self::assertFalse($upgraded->record->get('anonymous'));
        self::assertSame('new@b.co', $upgraded->record->get('email'));
        self::assertSame($upgradedToken, $this->client->authStore->token());
        $request = $this->transport->lastRequest();
        self::assertSame('/api/collections/users/upgrade-anonymous', $request->path());
        self::assertSame($anonToken, $request->header('Authorization'));
        $sent = $request->json();
        self::assertSame('new@b.co', $sent['email']);
        self::assertSame('password123', $sent['password']);
        self::assertSame('password123', $sent['passwordConfirm']);
    }

    public function testClientConvenienceAnonymousMethodsUseUsersCollection(): void
    {
        $anonToken = TestJwt::future('a1', 'c1');
        $this->transport->enqueue(['token' => $anonToken, 'record' => ['id' => 'a1']]);
        $anon = $this->client->authAnonymous();
        self::assertSame($anonToken, $anon->token);
        self::assertSame('/api/collections/users/auth-anonymous', $this->transport->lastRequest()->path());

        $this->transport->enqueue(['token' => $anonToken, 'record' => ['id' => 'a1']]);
        $this->client->upgradeAnonymous('x@y.co', 'password123', 'password123');
        self::assertSame('/api/collections/users/upgrade-anonymous', $this->transport->lastRequest()->path());
    }

    public function testSubscribeAndUnsubscribeDelegateToRealtimeService(): void
    {
        $fake = new class($this->client) extends RealtimeService {
            public array $subscribed = [];

            public array $unsubscribed = [];

            public array $unsubscribedPrefixes = [];

            public bool $unsubCallableCalled = false;

            public function subscribe(string $topic, callable $callback, array $options = []): callable
            {
                $this->subscribed[] = [$topic, $options];

                return function (): void {
                    $this->unsubCallableCalled = true;
                };
            }

            public function unsubscribe(?string $topic = null): void
            {
                $this->unsubscribed[] = $topic;
            }

            public function unsubscribeByPrefix(string $prefix): void
            {
                $this->unsubscribedPrefixes[] = $prefix;
            }
        };
        $this->client->realtime = $fake;
        $service = $this->client->collection('posts');
        $events = [];
        $unsubscribe = $service->subscribe('rec1', static function (array $data) use (&$events): void {
            $events[] = $data;
        }, ['query' => ['expand' => 'owner']]);
        self::assertSame('posts/rec1', $fake->subscribed[0][0]);
        self::assertSame(['query' => ['expand' => 'owner']], $fake->subscribed[0][1]);
        $unsubscribe();
        self::assertTrue($fake->unsubCallableCalled);

        $service->unsubscribe('rec1');
        self::assertSame(['posts/rec1'], $fake->unsubscribed);
        $service->unsubscribe();
        self::assertSame(['posts'], $fake->unsubscribedPrefixes);

        $this->expectException(InvalidArgumentException::class);
        $service->subscribe('', static function (): void {
        });
    }

    public function testGetListWithSkipTotalFalseSendsZero(): void
    {
        $this->transport->enqueue(['page' => 1, 'perPage' => 30, 'items' => []]);
        $this->client->collection('posts')->getList(1, 30, ['skipTotal' => false]);
        self::assertSame('0', $this->transport->lastRequest()->queryParam('skipTotal'));
    }
}
