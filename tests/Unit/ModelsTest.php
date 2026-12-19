<?php

declare(strict_types=1);

namespace Coronet\Tests\Unit;

use Coronet\Record;
use Coronet\RecordAuthResponse;
use Coronet\ResultList;
use PHPUnit\Framework\TestCase;

final class ModelsTest extends TestCase
{
    public function testRecordSupportsArrayAccessJsonAndGetters(): void
    {
        $record = new Record([
            'id' => 'r1',
            'collectionId' => 'c1',
            'collectionName' => 'posts',
            'title' => 'hello',
            'count' => 42,
            'active' => true,
            'tags' => ['a', 'b'],
            'nested' => ['x' => 'y'],
            'nullable' => null,
            'expand' => [
                'owner' => ['id' => 'u1', 'name' => 'Owner'],
                'comments' => [
                    ['id' => 'm1', 'text' => 'first'],
                    ['id' => 'm2', 'text' => 'second'],
                ],
            ],
        ]);
        self::assertSame('r1', $record->id);
        self::assertSame('c1', $record->collectionId);
        self::assertSame('posts', $record->collectionName);
        self::assertSame('hello', $record->get('title'));
        self::assertSame('y', $record->get('nested.x'));
        self::assertSame('fallback', $record->get('missing', 'fallback'));
        self::assertSame('fallback', $record->get('nullable', 'fallback'));
        self::assertSame('hello', $record['title']);
        self::assertTrue(isset($record['count']));
        self::assertFalse(isset($record['missing']));
        self::assertSame('hello', $record->title);
        self::assertSame(['a', 'b'], $record['tags']);
        self::assertSame($record->toArray(), $record->jsonSerialize());
        self::assertSame('r1', $record->toArray()['id']);
        self::assertSame(['title', 'count', 'active'], array_slice(array_keys(iterator_to_array($record)), 3, 3));

        $record['title'] = 'changed';
        self::assertSame('changed', $record->get('title'));
        unset($record['title']);
        self::assertNull($record->get('title'));
    }

    public function testRecordExpandReturnsRecordListOrNull(): void
    {
        $record = new Record([
            'id' => 'r1',
            'expand' => [
                'owner' => ['id' => 'u1', 'name' => 'Owner'],
                'comments' => [
                    ['id' => 'm1', 'text' => 'first'],
                    ['id' => 'm2', 'text' => 'second'],
                ],
            ],
        ]);
        $owner = $record->expand('owner');
        self::assertInstanceOf(Record::class, $owner);
        self::assertSame('u1', $owner->id);
        self::assertSame('Owner', $owner->get('name'));

        $comments = $record->expand('comments');
        self::assertIsArray($comments);
        self::assertCount(2, $comments);
        self::assertInstanceOf(Record::class, $comments[0]);
        self::assertSame('first', $comments[0]->get('text'));

        self::assertNull($record->expand('missing'));
        self::assertNull((new Record(['id' => 'r2']))->expand('owner'));
    }

    public function testResultListIsIterableAndCountable(): void
    {
        $list = new ResultList(1, 2, 3, 2, [
            ['id' => 'a'],
            new Record(['id' => 'b']),
        ]);
        self::assertSame(1, $list->page);
        self::assertSame(2, $list->perPage);
        self::assertSame(3, $list->totalItems);
        self::assertSame(2, $list->totalPages);
        self::assertCount(2, $list);
        self::assertSame(['a', 'b'], array_map(static fn (Record $r): string => $r->id, iterator_to_array($list)));
        $json = $list->jsonSerialize();
        self::assertSame(['a', 'b'], array_map(static fn (array $r): string => (string) $r['id'], $json['items']));
    }

    public function testRecordAuthResponseHoldsFields(): void
    {
        $record = new Record(['id' => 'u1']);
        $response = new RecordAuthResponse('tok', $record, ['accessToken' => 'at']);
        self::assertSame('tok', $response->token);
        self::assertSame($record, $response->record);
        self::assertSame(['accessToken' => 'at'], $response->meta);
        $noMeta = new RecordAuthResponse('tok2', new Record());
        self::assertNull($noMeta->meta);
    }
}
