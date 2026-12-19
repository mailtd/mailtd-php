<?php

declare(strict_types=1);

namespace MailTd\Tests;

use MailTd\Client;
use PHPUnit\Framework\TestCase;

/** Run real HTTP requests against an ephemeral loopback server, with no API credentials. */
abstract class HttpTestCase extends TestCase
{
    private $process;
    private array $pipes = [];
    protected string $baseUrl;

    protected function client(array $responses, ?string $token = 'td_test', int $maxRetries = 3): Client
    {
        $this->process = proc_open(
            [PHP_BINARY, __DIR__ . '/server.php'],
            [['pipe', 'r'], ['pipe', 'w'], STDERR],
            $pipes,
        );
        self::assertIsResource($this->process);
        $this->pipes = $pipes;
        stream_set_timeout($pipes[1], 5);
        foreach ($responses as $reply) {
            if ($reply !== null) {
                $body = is_string($reply[1]) ? $reply[1] : json_encode($reply[1], JSON_THROW_ON_ERROR);
                $reply[1] = base64_encode($body);
            }
            fwrite($pipes[0], json_encode($reply, JSON_THROW_ON_ERROR) . "\n");
        }
        fclose($pipes[0]);
        $address = trim((string) fgets($pipes[1]));
        self::assertStringStartsWith('127.0.0.1:', $address);
        $this->baseUrl = "http://$address/gateway";

        return $token === null
            ? Client::guest(baseUrl: $this->baseUrl, timeout: 3)
            : new Client($token, $this->baseUrl, timeout: 3, maxRetries: $maxRetries);
    }

    protected function request(string $method, string $path, ?string $token = 'td_test'): array
    {
        $request = json_decode((string) fgets($this->pipes[1]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame("$method /gateway/api/v2$path HTTP/1.1", $request['line']);
        if ($token === null) {
            self::assertArrayNotHasKey('authorization', $request['headers']);
        } else {
            self::assertSame("Bearer $token", $request['headers']['authorization']);
        }
        self::assertSame('mailtd-php/' . Client::VERSION, $request['headers']['user-agent']);
        $request['body'] = base64_decode($request['body']);

        return $request;
    }

    protected function payload(string $method, string $path, ?string $token = 'td_test'): array
    {
        $request = $this->request($method, $path, $token);
        self::assertSame('application/json', $request['headers']['content-type']);

        return json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            fclose($this->pipes[1]);
            proc_close($this->process);
        }
    }
}
