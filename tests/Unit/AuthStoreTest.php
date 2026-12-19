<?php

declare(strict_types=1);

namespace Coronet\Tests\Unit;

use Coronet\AuthStore;
use Coronet\CallbackAuthStore;
use Coronet\Jwt;
use Coronet\MemoryAuthStore;
use Coronet\Record;
use Coronet\SessionAuthStore;
use Coronet\Tests\Support\TestJwt;
use PHPUnit\Framework\TestCase;

final class AuthStoreTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SESSION);
    }

    public function testMemoryStoreSavesClearsAndNotifiesListeners(): void
    {
        $store = new MemoryAuthStore();
        self::assertSame('', $store->token());
        self::assertNull($store->record());
        self::assertFalse($store->isValid());

        $events = [];
        $unsubscribe = $store->onChange(static function (string $token, ?Record $record) use (&$events): void {
            $events[] = [$token, $record?->id];
        });

        $token = TestJwt::future();
        $store->save($token, new Record(['id' => 'r1']));
        self::assertSame($token, $store->token());
        self::assertSame('r1', $store->record()?->id);
        self::assertTrue($store->isValid());
        self::assertCount(1, $events);

        $store->clear();
        self::assertSame('', $store->token());
        self::assertNull($store->record());
        self::assertCount(2, $events);

        $unsubscribe();
        $store->save($token, null);
        self::assertCount(2, $events);
    }

    public function testOnChangeFireImmediatelyInvokesListenerRightAway(): void
    {
        $store = new MemoryAuthStore();
        $token = TestJwt::future();
        $store->save($token, new Record(['id' => 'r1']));
        $seen = '';
        $store->onChange(static function (string $t, ?Record $r) use (&$seen): void {
            $seen = $t . ':' . $r?->id;
        }, true);
        self::assertSame($token . ':r1', $seen);
    }

    public function testTokenValidationChecksExpClaim(): void
    {
        self::assertTrue((new MemoryAuthStore(TestJwt::future(expiresInSeconds: 3600)))->isValid());
        self::assertFalse((new MemoryAuthStore(TestJwt::expired()))->isValid());
        self::assertFalse((new MemoryAuthStore(''))->isValid());
        self::assertFalse((new MemoryAuthStore('not-a-jwt'))->isValid());
        self::assertFalse((new MemoryAuthStore('a.b.c'))->isValid());
        self::assertSame('u1', Jwt::getTokenPayload(TestJwt::future())['id']);
        self::assertSame([], Jwt::getTokenPayload('bad'));
        self::assertTrue(Jwt::isTokenExpired(TestJwt::expired()));
        self::assertFalse(Jwt::isTokenExpired(TestJwt::future()));
        $noExp = TestJwt::fake('{"id":"u1"}');
        self::assertFalse(Jwt::isTokenExpired($noExp));
    }

    public function testIsSuperuserChecksTokenTypeAndRecordCollection(): void
    {
        self::assertTrue(
            (new MemoryAuthStore(
                TestJwt::future(collectionId: 'pbc_2773867675'),
                ['id' => 's1', 'collectionName' => '_superusers'],
            ))->isSuperuser(),
        );
        self::assertFalse(
            (new MemoryAuthStore(
                TestJwt::future(collectionId: 'pbc_2773867675'),
                ['id' => 'u1', 'collectionName' => 'users'],
            ))->isSuperuser(),
        );
        // Without a loaded record, allow the known _superusers collection id
        self::assertTrue((new MemoryAuthStore(TestJwt::future(collectionId: 'pbc_3142635823')))->isSuperuser());
        self::assertFalse((new MemoryAuthStore(TestJwt::future(collectionId: 'c1', type: 'file')))->isSuperuser());
        self::assertFalse((new MemoryAuthStore(''))->isSuperuser());
    }

    public function testSessionStorePersistsAcrossInstancesWithoutStartingSession(): void
    {
        $_SESSION = [];
        $store = new SessionAuthStore();
        self::assertSame('', $store->token());
        self::assertNull($store->record());

        $token = TestJwt::future();
        $store->save($token, ['id' => 'u1', 'collectionName' => 'users']);
        self::assertSame($token, $store->token());
        self::assertSame('u1', $store->record()?->id);
        self::assertArrayHasKey('coronet_auth', $_SESSION);
        self::assertIsString($_SESSION['coronet_auth']);

        $reloaded = new SessionAuthStore();
        self::assertSame($token, $reloaded->token());
        self::assertSame('u1', $reloaded->record()?->id);

        $reloaded->clear();
        self::assertSame('', $reloaded->token());
        self::assertNull($reloaded->record());
        self::assertArrayNotHasKey('coronet_auth', $_SESSION);
    }

    public function testSessionStoreSupportsCustomKeyAndArrayPayload(): void
    {
        $token = TestJwt::future();
        $_SESSION = ['custom' => ['token' => $token, 'record' => ['id' => 'u2']]];
        $store = new SessionAuthStore('custom');
        self::assertSame($token, $store->token());
        self::assertSame('u2', $store->record()?->id);
    }

    public function testCallbackStoreLoadsInitialStateAndPersistsChanges(): void
    {
        $token = TestJwt::future();
        $initial = json_encode([
            'token' => $token,
            'record' => [
                'id' => 'u1',
                'collectionName' => 'users',
            ],
        ], JSON_THROW_ON_ERROR);
        $writes = [];
        $store = new CallbackAuthStore(
            static fn (): string => $initial,
            static function (string $serialized) use (&$writes): void {
                $writes[] = $serialized;
            },
        );
        self::assertSame($token, $store->token());
        self::assertSame('u1', $store->record()?->id);
        self::assertSame('users', $store->record()?->collectionName);
        self::assertTrue($store->isValid());
        self::assertSame([], $writes);

        $store->save($token, new Record(['id' => 'u1', 'collectionName' => 'users']));
        self::assertCount(1, $writes);
        $first = json_decode($writes[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($token, $first['token']);
        self::assertSame('u1', $first['record']['id']);

        $store->clear();
        self::assertCount(2, $writes);
        $second = json_decode($writes[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('', $second['token']);
        self::assertNull($second['record']);
    }

    public function testCallbackStoreIgnoresMalformedInitialAndSupportsModelKey(): void
    {
        $writes = [];
        $store = new CallbackAuthStore(
            static fn (): string => 'not json',
            static function (string $serialized) use (&$writes): void {
                $writes[] = $serialized;
            },
        );
        self::assertSame('', $store->token());
        self::assertNull($store->record());
        self::assertSame([], $writes);

        $token = TestJwt::future();
        $store2 = new CallbackAuthStore(
            static fn (): array => ['token' => $token, 'model' => ['id' => 'u2']],
            static function (string $serialized): void {
            },
        );
        self::assertSame('u2', $store2->record()?->id);
    }

    public function testBaseAuthStoreIsUsableDirectly(): void
    {
        $store = new AuthStore();
        $token = TestJwt::future();
        $store->save($token, null);
        self::assertSame($token, $store->token());
        self::assertTrue($store->isValid());
    }
}
