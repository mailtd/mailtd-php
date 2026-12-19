<?php

declare(strict_types=1);

namespace MailTd\Tests;

use MailTd\Exception\ApiException;
use MailTd\Exception\ProtocolException;
use MailTd\Exception\TransportException;
use MailTd\Internal\InboxStream;
use PHPUnit\Framework\Attributes\DataProvider;

final class InboxStreamTest extends HttpTestCase
{
    private const HEADERS = ['Content-Type' => 'text/event-stream; charset=utf-8'];

    public function testUtf8AndCrlfCanSplitAtEveryByte(): void
    {
        $messages = [];
        $parser = new InboxStream(static function ($event) use (&$messages): void {
            $messages[] = $event;
        });
        $frame = ": ping\r\n\r\nevent: message\r\ndata: {\"id\":\"m\",\r\ndata: \"subject\":\"你好\"}\r\n\r\n";
        foreach (str_split($frame) as $byte) {
            $parser->feed($byte);
        }
        self::assertSame([['id' => 'm', 'subject' => '你好']], $messages);
    }

    public function testOversizedPartialLineIsRejectedBeforeDelimiter(): void
    {
        $parser = new InboxStream(static fn () => self::fail('Unexpected event'));
        $this->expectException(ProtocolException::class);
        $parser->feed(str_repeat('x', 65_537));
    }

    public function testReturningFalseStopsWithinTheSameChunk(): void
    {
        $frame = "data: {\"id\":\"first\"}\n\ndata: {\"id\":\"other\"}\n\n";
        $client = $this->client([[200, $frame, self::HEADERS]]);
        $ids = [];
        $client->catchAll->streamMessages('private', static function ($event) use (&$ids): bool {
            $ids[] = $event['id'];

            return false;
        }, inbox: 'qa');
        self::assertSame(['first'], $ids);
        $request = $this->request('GET', '/domains/private/stream/qa');
        self::assertSame('text/event-stream', $request['headers']['accept']);
    }

    public static function terminalEvents(): array
    {
        return [
            ['reconnect', '{"retry_ms":1000}', 'reconnect'],
            ['quota_exceeded', '{}', 'quota_exceeded'],
            ['error', '{"error":"slow_consumer"}', 'slow_consumer'],
        ];
    }

    #[DataProvider('terminalEvents')]
    public function testTerminalEventIsNotAMessage(string $event, string $data, string $code): void
    {
        $client = $this->client([[200, "event: $event\ndata: $data\n\n", self::HEADERS]]);
        try {
            $client->catchAll->streamMessages('private', static fn () => self::fail('Unexpected message'));
            self::fail('Expected terminal event');
        } catch (ApiException $error) {
            self::assertSame(200, $error->status);
            self::assertSame($code, $error->errorCode);
            if ($event === 'reconnect') {
                self::assertSame(1000, $error->details['retry_ms']);
            }
        }
    }

    public function testDisconnectBeforeBlankLineDoesNotDeliverAPartialMessage(): void
    {
        $client = $this->client([[200, "data: {\"id\":\"partial\"}\n", self::HEADERS]]);
        $this->expectException(TransportException::class);
        $client->catchAll->streamMessages('private', static fn () => self::fail('Partial message'));
    }
}
