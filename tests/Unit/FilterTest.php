<?php

declare(strict_types=1);

namespace Coronet\Tests\Unit;

use Coronet\Client;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class FilterTest extends TestCase
{
    private Client $pb;

    protected function setUp(): void
    {
        $this->pb = new Client('http://127.0.0.1');
    }

    public function testReturnsRawFilterWhenParamsEmpty(): void
    {
        self::assertSame("title = 'x'", $this->pb->filter("title = 'x'"));
        self::assertSame("title = 'x'", $this->pb->filter("title = 'x'", []));
    }

    public function testStringValuesAreQuotedAndSingleQuotesEscaped(): void
    {
        self::assertSame("title = 'example'", $this->pb->filter('title = {:title}', ['title' => 'example']));
        self::assertSame("title = 'test\\'1'", $this->pb->filter('title = {:title}', ['title' => "test'1"]));
        // JS SDK only escapes single quotes, not backslashes
        self::assertSame("title = 'a\\b'", $this->pb->filter('title = {:title}', ['title' => 'a\\b']));
        self::assertSame("title = ''", $this->pb->filter('title = {:title}', ['title' => '']));
    }

    public function testNumberAndBooleanValuesAreUnquoted(): void
    {
        self::assertSame('count = 123', $this->pb->filter('count = {:v}', ['v' => 123]));
        self::assertSame('count = -10', $this->pb->filter('count = {:v}', ['v' => -10]));
        self::assertSame('count = 1.5', $this->pb->filter('count = {:v}', ['v' => 1.5]));
        self::assertSame('count = 1', $this->pb->filter('count = {:v}', ['v' => 1.0]));
        self::assertSame('active = true', $this->pb->filter('active = {:v}', ['v' => true]));
        self::assertSame('active = false', $this->pb->filter('active = {:v}', ['v' => false]));
    }

    public function testNullValuesBecomeNullLiteral(): void
    {
        self::assertSame('deleted = null', $this->pb->filter('deleted = {:v}', ['v' => null]));
    }

    public function testDatesUsePocketBaseDatetimeFormat(): void
    {
        self::assertSame(
            "created > '1970-01-01 00:00:00.000Z'",
            $this->pb->filter('created > {:d}', ['d' => new DateTimeImmutable('@0')]),
        );
        $date = DateTimeImmutable::createFromFormat('U.u', '1683356889.123', new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $date);
        self::assertSame(
            "created > '2023-05-06 07:08:09.123Z'",
            $this->pb->filter('created > {:d}', ['d' => $date]),
        );
    }

    public function testObjectsAndArraysAreJsonEncodedInSingleQuotesWithEscapedQuotes(): void
    {
        self::assertSame("tags = '[1,2]'", $this->pb->filter('tags = {:v}', ['v' => [1, 2]]));
        self::assertSame("data = '{\"a\":1}'", $this->pb->filter('data = {:v}', ['v' => ['a' => 1]]));
        self::assertSame(
            "data = '{\"a\":\"b\\'c\"}'",
            $this->pb->filter('data = {:v}', ['v' => ['a' => "b'c"]]),
        );
    }

    public function testReplacesAllOccurrencesAndLeavesUnknownPlaceholders(): void
    {
        self::assertSame(
            "title = 'x' || other = 'x'",
            $this->pb->filter('title = {:q} || other = {:q}', ['q' => 'x']),
        );
        self::assertSame(
            "title = 'x' && other = {:missing}",
            $this->pb->filter('title = {:q} && other = {:missing}', ['q' => 'x']),
        );
        self::assertSame(
            "a = 1 && b = 'two' && c = null && d = true",
            $this->pb->filter(
                'a = {:a} && b = {:b} && c = {:c} && d = {:d}',
                ['a' => 1, 'b' => 'two', 'c' => null, 'd' => true],
            ),
        );
    }

    public function testPlaceholderKeysWithPunctuationAreReplacedLiterally(): void
    {
        self::assertSame("a = 'x'", $this->pb->filter('a = {:user.id}', ['user.id' => 'x']));
        self::assertSame('a = 1', $this->pb->filter('a = {:a+b}', ['a+b' => 1]));
    }
}
