<?php

declare(strict_types=1);

namespace Coronet\Tests\Unit;

use Coronet\Client;
use Coronet\ClientResponseError;
use Coronet\Tests\Support\MockTransport;
use Coronet\Tests\Support\TestJwt;
use Coronet\Util;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RealtimeServiceTest extends TestCase
{
    private MockTransport $transport;

    private Client $client;

    protected function setUp(): void
    {
        $this->transport = new MockTransport();
        $this->client = new Client('http://example.com', transport: $this->transport);
    }

    private function sseFrame(string $id, string $event, string $data): string
    {
        return 'id:' . $id . "\n" . 'event:' . $event . "\n" . 'data:' . $data . "\n\n";
    }

    private function pbConnectFrame(string $clientId): string
    {
        return $this->sseFrame($clientId, 'PB_CONNECT', json_encode(['clientId' => $clientId], JSON_THROW_ON_ERROR));
    }

    public function testSubscribeConnectsViaSsePostsSubscriptionsWithOptionsAndDispatchesEvents(): void
    {
        $token = TestJwt::future('u1', 'users');
        $this->client->authStore->save($token, null);

        $expectedOptions = '{"query":{"filter":"title = \'a\'","fields":"id,title"},"headers":{"X-Role":"admin"}}';
        $expectedKey = 'posts/*?options=' . Util::encodeURIComponent($expectedOptions);
        $eventData = null;
        $this->transport->enqueueStream([
            $this->pbConnectFrame('cid123'),
            $this->sseFrame(
                'cid123',
                $expectedKey,
                '{"action":"create","record":{"id":"r1","title":"hello"}}',
            ),
        ]);
        $this->transport->enqueue('', 204);

        $this->client->realtime->subscribe(
            'posts/*',
            static function (array $event) use (&$eventData): void {
                $eventData = $event;
            },
            [
                'query' => ['filter' => "title = 'a'", 'fields' => 'id,title'],
                'headers' => ['X-Role' => 'admin'],
            ],
        );

        $this->client->realtime->listen(5.0, static function () use (&$eventData): bool {
            return $eventData !== null;
        });

        self::assertSame(2, $this->transport->count());
        $get = $this->transport->request(0);
        self::assertSame('GET', $get->method);
        self::assertSame('/api/realtime', $get->path());
        self::assertSame('text/event-stream', $get->header('Accept'));
        self::assertSame($token, $get->header('Authorization'));

        $post = $this->transport->request(1);
        self::assertSame('POST', $post->method);
        self::assertSame('/api/realtime', $post->path());
        self::assertSame($token, $post->header('Authorization'));
        $postBody = $post->json();
        self::assertIsArray($postBody);
        self::assertSame('cid123', $postBody['clientId']);
        self::assertSame([$expectedKey], $postBody['subscriptions']);
        $key = $postBody['subscriptions'][0];
        self::assertStringStartsWith('posts/*?options=', $key);
        $decoded = rawurldecode(substr($key, strpos($key, 'options=') + 8));
        $options = json_decode($decoded, true);
        self::assertIsArray($options);
        self::assertSame("title = 'a'", $options['query']['filter']);
        self::assertSame('id,title', $options['query']['fields']);
        self::assertSame('admin', $options['headers']['X-Role']);

        self::assertIsArray($eventData);
        self::assertSame('create', $eventData['action']);
        self::assertSame('r1', $eventData['record']['id']);
        self::assertSame('hello', $eventData['record']['title']);
        self::assertFalse($this->client->realtime->isConnected());
        self::assertSame('', $this->client->realtime->clientId);
    }

    public function testSubscribeWithoutOptionsUsesRawTopicAndMultipleListenersShareSubscription(): void
    {
        $firstEvents = 0;
        $secondEvents = 0;
        $unsubscribe1 = $this->client->realtime->subscribe('posts/*', static function () use (&$firstEvents): void {
            $firstEvents++;
        });
        $this->client->realtime->subscribe('posts/*', static function () use (&$secondEvents): void {
            $secondEvents++;
        });

        $this->transport->enqueueStream([
            $this->pbConnectFrame('cid1'),
            $this->sseFrame('cid1', 'posts/*', '{"action":"create","id":"1"}'),
        ]);
        $this->transport->enqueue('', 204);
        $this->client->realtime->listen(5.0, static function () use (&$secondEvents): bool {
            return $secondEvents >= 1;
        });
        self::assertSame(1, $firstEvents);
        self::assertSame(1, $secondEvents);
        $post = $this->transport->request(1);
        $postBody = $post->json();
        self::assertIsArray($postBody);
        self::assertSame(['posts/*'], $postBody['subscriptions']);

        // Unsubscribing one listener keeps the other one active.
        $unsubscribe1();
        $this->transport->enqueueStream([
            $this->pbConnectFrame('cid2'),
            $this->sseFrame('cid2', 'posts/*', '{"action":"update","id":"1"}'),
        ]);
        $this->transport->enqueue('', 204);
        $this->client->realtime->listen(5.0, static function () use (&$secondEvents): bool {
            return $secondEvents >= 2;
        });
        self::assertSame(1, $firstEvents);
        self::assertSame(2, $secondEvents);
        $secondPost = $this->transport->lastRequest();
        self::assertSame('POST', $secondPost->method);
    }

    public function testUnsubscribeVariantsRemoveMatchingTopics(): void
    {
        $noop = static function (): void {
        };
        $this->client->realtime->subscribe('posts/*', $noop);
        $this->client->realtime->subscribe('posts/1', $noop);
        $this->client->realtime->subscribe('users/1', $noop);
        $this->client->realtime->subscribe('users/2', $noop, ['query' => ['x' => '1']]);

        $this->client->realtime->unsubscribeByPrefix('posts');
        $this->client->realtime->unsubscribe('users/1');

        $this->transport->enqueueStream([$this->pbConnectFrame('cid1')]);
        $this->transport->enqueue('', 204);
        $this->client->realtime->listen(5.0, static function (): bool {
            return true;
        });

        $post = $this->transport->lastRequest();
        self::assertSame('POST', $post->method);
        $postBody = $post->json();
        self::assertIsArray($postBody);
        self::assertCount(1, $postBody['subscriptions']);
        self::assertStringStartsWith('users/2?options=', $postBody['subscriptions'][0]);
    }

    public function testUnsubscribeAllInsideCallbackDisconnectsWithEmptyActiveList(): void
    {
        $disconnected = [];
        $this->client->realtime->onDisconnect = static function (array $active) use (&$disconnected): void {
            $disconnected[] = $active;
        };
        $this->transport->enqueueStream([
            $this->pbConnectFrame('cid1'),
            $this->sseFrame('cid1', 'posts/*', '{"action":"create"}'),
        ]);
        $this->transport->enqueue('', 204);

        $this->client->realtime->subscribe('posts/*', function (): void {
            $this->client->realtime->unsubscribe();
        });
        $this->client->realtime->listen(5.0);

        self::assertCount(2, $this->transport->requests);
        self::assertNotEmpty($disconnected);
        self::assertSame([], $disconnected[count($disconnected) - 1]);
        self::assertFalse($this->client->realtime->isConnected());
    }

    public function testReconnectUsesBackoffResubscribesAndReportsActiveSubscriptions(): void
    {
        $token = TestJwt::future('u1', 'users');
        $this->client->authStore->save($token, null);

        $this->transport->enqueueStream([$this->pbConnectFrame('cid1')]);
        $this->transport->enqueue('', 204);
        $this->transport->enqueueStream([
            $this->pbConnectFrame('cid2'),
            $this->sseFrame('cid2', 'posts/*', '{"action":"create","id":"r1"}'),
        ]);
        $this->transport->enqueue('', 204);

        $disconnected = [];
        $this->client->realtime->onDisconnect = static function (array $active) use (&$disconnected): void {
            $disconnected[] = $active;
        };
        $event = null;
        $this->client->realtime->subscribe('posts/*', static function (array $data) use (&$event): void {
            $event = $data;
        });

        $started = microtime(true);
        $this->client->realtime->listen(5.0, static function () use (&$event): bool {
            return $event !== null;
        });
        $elapsed = microtime(true) - $started;

        self::assertGreaterThanOrEqual(0.15, $elapsed, 'first reconnect should wait for the 200ms backoff');
        self::assertCount(4, $this->transport->requests);
        $get1 = $this->transport->request(0);
        $post1 = $this->transport->request(1);
        $get2 = $this->transport->request(2);
        $post2 = $this->transport->request(3);
        self::assertSame('GET', $get1->method);
        self::assertSame('POST', $post1->method);
        self::assertSame('GET', $get2->method);
        self::assertSame('POST', $post2->method);
        self::assertSame($token, $post1->header('Authorization'));
        self::assertSame($token, $post2->header('Authorization'));
        $body1 = $post1->json();
        $body2 = $post2->json();
        self::assertIsArray($body1);
        self::assertIsArray($body2);
        self::assertSame('cid1', $body1['clientId']);
        self::assertSame('cid2', $body2['clientId']);
        self::assertSame(['posts/*'], $body2['subscriptions']);
        self::assertContains(['posts/*'], $disconnected);
        self::assertIsArray($event);
        self::assertSame('r1', $event['id']);
    }

    public function testAuthTokenChangeWhileConnectedRepostsSubscriptions(): void
    {
        $token1 = TestJwt::future('u1', 'users');
        $token2 = TestJwt::future('u2', 'users');
        $this->client->authStore->save($token1, null);

        $this->transport->enqueueStream([
            $this->pbConnectFrame('cid1'),
            $this->sseFrame('cid1', 'posts/*', '{"action":"create"}'),
        ]);
        $this->transport->enqueue('', 204);
        $this->transport->enqueue('', 204);

        $this->client->realtime->subscribe('posts/*', function () use ($token2): void {
            $this->client->authStore->save($token2, null);
        });
        $this->client->realtime->listen(5.0, function () use ($token2): bool {
            return $this->client->authStore->token() === $token2;
        });

        self::assertCount(3, $this->transport->requests);
        $post1 = $this->transport->request(1);
        $post2 = $this->transport->request(2);
        self::assertSame('POST', $post1->method);
        self::assertSame($token1, $post1->header('Authorization'));
        self::assertSame('POST', $post2->method);
        self::assertSame($token2, $post2->header('Authorization'));
        $body2 = $post2->json();
        self::assertIsArray($body2);
        self::assertSame('cid1', $body2['clientId']);
        self::assertSame(['posts/*'], $body2['subscriptions']);
    }

    public function testStopInsideCallbackAbortsRemainingEvents(): void
    {
        $this->transport->enqueueStream([
            $this->pbConnectFrame('cid1'),
            $this->sseFrame('cid1', 'posts/*', '{"action":"first"}'),
            $this->sseFrame('cid1', 'posts/*', '{"action":"second"}'),
        ]);
        $this->transport->enqueue('', 204);

        $events = [];
        $this->client->realtime->subscribe('posts/*', function (array $event) use (&$events): void {
            $events[] = $event['action'];
            $this->client->realtime->stop();
        });
        $this->client->realtime->listen(5.0);

        self::assertSame(['first'], $events);
    }

    public function testInitialConnectionFailureThrowsClientResponseError(): void
    {
        $this->transport->enqueueStream(['{"message":"boom"}'], 500);
        $this->client->realtime->subscribe('posts/*', static function (): void {
        });
        try {
            $this->client->realtime->listen(5.0);
            self::fail('Expected ClientResponseError');
        } catch (ClientResponseError $error) {
            self::assertSame(500, $error->status);
            self::assertSame('boom', $error->getMessage());
        }
        self::assertFalse($this->client->realtime->isConnected());
        self::assertSame(1, $this->transport->count());
    }

    public function testSubscribeValidatesTopicAndListenWithNoSubscriptionsReturnsImmediately(): void
    {
        try {
            $this->client->realtime->subscribe('', static function (): void {
            });
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $error) {
            self::assertSame('topic must be set.', $error->getMessage());
        }

        $this->client->realtime->listen(1.0);
        self::assertSame(0, $this->transport->count());
    }
}
