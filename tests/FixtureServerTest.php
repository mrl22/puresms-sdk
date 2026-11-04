<?php

declare(strict_types=1);

namespace PureSms\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PureSms\PureSms;
use RuntimeException;

final class FixtureServerTest extends TestCase
{
    /** @var resource|null */
    private static $serverProcess;

    private static string $baseUrl;

    private static string $logPath;

    public static function setUpBeforeClass(): void
    {
        self::$logPath = tempnam(sys_get_temp_dir(), 'puresms-test-');
        if (self::$logPath === false) {
            self::fail('Unable to create fixture log file.');
        }

        $port = self::findAvailablePort();
        putenv('PURESMS_FIXTURE_LOG=' . self::$logPath);

        $outputPath = tempnam(sys_get_temp_dir(), 'puresms-server-output-');
        if ($outputPath === false) {
            self::fail('Unable to create fixture server output file.');
        }

        $pipes = [];
        self::$serverProcess = proc_open(
            [
                PHP_BINARY,
                '-S',
                '127.0.0.1:' . $port,
                __DIR__ . '/fixtures/router.php',
            ],
            [
                0 => ['pipe', 'r'],
                1 => ['file', $outputPath, 'a'],
                2 => ['file', $outputPath, 'a'],
            ],
            $pipes,
            __DIR__ . '/fixtures'
        );

        if (!is_resource(self::$serverProcess)) {
            self::fail('Unable to start the fixture server.');
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        self::waitForServer($port);
        self::$baseUrl = 'http://127.0.0.1:' . $port;
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$serverProcess)) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
        }

        if (isset(self::$logPath)) {
            @unlink(self::$logPath);
        }
    }

    protected function setUp(): void
    {
        file_put_contents(self::$logPath, '');
    }

    public function testItSendsASingleSmsWithNormalisedOptions(): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl);
        self::assertSame(0, $client->sandbox);
        $response = $client->send(
            '+447700900123',
            'Hello from PHP',
            null,
            [
                'sendAtUtc' => new DateTimeImmutable('2026-07-21 13:45:00', new DateTimeZone('Europe/London')),
                'clientReference' => 'order-42',
                'unicode' => 'Allow',
                'enableLinkShortening' => true,
            ]
        );

        self::assertSame(['id' => '123', 'countryCode' => 'GB'], $response);

        $request = $this->lastRequest();
        self::assertSame('POST', $request['method']);
        self::assertSame('/sms/send', $request['path']);
        self::assertSame('test-api-key', $request['headers']['x-api-key']);
        self::assertSame('application/json', $request['headers']['content-type']);
        self::assertSame([
            'sender' => 'DefaultSender',
            'recipient' => '+447700900123',
            'content' => 'Hello from PHP',
            'sendAtUtc' => '2026-07-21T12:45:00Z',
            'clientReference' => 'order-42',
            'unicode' => 'Allow',
            'enableLinkShortening' => true,
        ], $request['json']);
    }

    public function testItSendsABatchAndAcceptsMultiStatus(): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl);
        $response = $client->sendBatch(
            [
                [
                    'recipient' => '+447700900123',
                    'content' => 'First message',
                    'clientReference' => 'first',
                    'unicode' => 'Strip',
                ],
            ],
            [
                'sendAtUtc' => new DateTimeImmutable('2026-07-21 12:00:00', new DateTimeZone('UTC')),
                'enableLinkShortening' => false,
            ]
        );

        self::assertSame([
            'batchId' => '456',
            'messageCount' => 1,
            'errors' => [
                ['index' => 1, 'error' => 'example validation error'],
            ],
        ], $response);

        $request = $this->lastRequest();
        self::assertSame('/sms/send/bulk', $request['path']);
        self::assertSame([
            'messages' => [
                [
                    'sender' => 'DefaultSender',
                    'recipient' => '+447700900123',
                    'content' => 'First message',
                    'unicode' => 'Strip',
                    'clientReference' => 'first',
                ],
            ],
            'sendAtUtc' => '2026-07-21T12:00:00Z',
            'enableLinkShortening' => false,
        ], $request['json']);
    }

    public function testItCancelsScheduledMessagesAndBatches(): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl);
        $client->sandbox = 3;

        self::assertTrue($client->cancelScheduledSms(123));
        self::assertSame('/sms/send/123', $this->lastRequest()['path']);
        self::assertSame('DELETE', $this->lastRequest()['method']);

        self::assertSame([
            'cancelledCount' => 2,
            'reason' => null,
            'errors' => [],
        ], $client->cancelScheduledBatch('456'));
        self::assertSame('/sms/send/bulk/456', $this->lastRequest()['path']);
        self::assertSame('DELETE', $this->lastRequest()['method']);
    }

    #[DataProvider('sandboxModes')]
    public function testItAppliesSandboxModeToSingleAndBatchRecipients(int|bool $mode, ?string $simulator): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl);
        $client->sandbox = $mode;
        self::assertSame((int) $mode, $client->sandbox);
        self::assertTrue(isset($client->sandbox));

        $response = $client->send('+447700900123', 'Single message', 'OtherSender', ['clientReference' => 'single']);
        self::assertSame(['id' => '123', 'countryCode' => 'GB'], $response);
        $request = $this->lastRequest();
        self::assertSame('/sms/send', $request['path']);
        self::assertSame('test-api-key', $request['headers']['x-api-key']);
        self::assertSame([
            'sender' => 'OtherSender',
            'recipient' => $simulator ?? '+447700900123',
            'content' => 'Single message',
            'clientReference' => 'single',
        ], $request['json']);

        $messages = [
            ['recipient' => '+447700900123', 'content' => 'First message', 'clientReference' => 'first'],
            ['recipient' => '+447700900124', 'content' => 'Second message', 'sender' => 'OtherSender', 'unicode' => 'Strip'],
        ];
        $originalMessages = $messages;
        $response = $client->sendBatch($messages, ['enableLinkShortening' => false]);
        self::assertSame('456', $response['batchId']);
        self::assertSame([['index' => 1, 'error' => 'example validation error']], $response['errors']);
        self::assertSame($originalMessages, $messages);
        $request = $this->lastRequest();
        self::assertSame('/sms/send/bulk', $request['path']);
        self::assertSame([
            'messages' => [
                [
                    'sender' => 'DefaultSender',
                    'recipient' => $simulator ?? '+447700900123',
                    'content' => 'First message',
                    'clientReference' => 'first',
                ],
                [
                    'sender' => 'OtherSender',
                    'recipient' => $simulator ?? '+447700900124',
                    'content' => 'Second message',
                    'unicode' => 'Strip',
                ],
            ],
            'enableLinkShortening' => false,
        ], $request['json']);
    }

    public static function sandboxModes(): iterable
    {
        yield 'disabled' => [0, null];
        yield 'false disables' => [false, null];
        yield 'delivers' => [1, '+447700900001'];
        yield 'true delivers' => [true, '+447700900001'];
        yield 'fails' => [2, '+447700900002'];
        yield 'replies' => [3, '+447700900003'];
    }

    public function testItCanChangeSandboxModeBetweenCalls(): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl);
        $options = ['sendAtUtc' => new DateTimeImmutable('2026-11-05T12:00:00Z')];

        foreach (self::sandboxModes() as [$mode, $simulator]) {
            $client->sandbox = $mode;
            $client->send('+447700900123', 'Scheduled message', null, $options);
            self::assertSame($simulator ?? '+447700900123', $this->lastRequest()['json']['recipient']);
            self::assertSame('2026-11-05T12:00:00Z', $this->lastRequest()['json']['sendAtUtc']);
            $client->sendBatch([['recipient' => '+447700900124', 'content' => 'Batch message']]);
            self::assertSame($simulator ?? '+447700900124', $this->lastRequest()['json']['messages'][0]['recipient']);
        }

        $client->sandbox = false;
        $client->send('+447700900125', 'Normal sending restored');
        self::assertSame('+447700900125', $this->lastRequest()['json']['recipient']);
    }

    #[DataProvider('invalidSandboxModes')]
    public function testItRejectsInvalidSandboxAssignmentsAndPreservesThePreviousMode(mixed $mode): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl);
        $client->sandbox = 2;

        try {
            $client->sandbox = $mode;
            self::fail('Expected invalid sandbox assignment to throw immediately.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('sandbox must be', $exception->getMessage());
        }

        self::assertSame(2, $client->sandbox);
        self::assertSame('', file_get_contents(self::$logPath));
        $client->send('+447700900123', 'Previous mode retained');
        self::assertSame('+447700900002', $this->lastRequest()['json']['recipient']);
    }

    public static function invalidSandboxModes(): iterable
    {
        yield 'negative integer' => [-1];
        yield 'unknown mode' => [4];
        yield 'numeric string' => ['1'];
        yield 'zero string' => ['0'];
        yield 'boolean string' => ['false'];
        yield 'empty string' => [''];
        yield 'float' => [1.0];
        yield 'zero float' => [0.0];
        yield 'null' => [null];
        yield 'array' => [[]];
        yield 'object' => [new \stdClass()];
    }

    public function testSandboxStillRequiresValidOriginalRecipientsBeforeMakingARequest(): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl);

        foreach ([1, 2, 3] as $mode) {
            $client->sandbox = $mode;
            $operations = [
                fn () => $client->send('', 'Missing recipient'),
                fn () => $client->send('   ', 'Blank recipient'),
                fn () => $client->sendBatch([['content' => 'Missing recipient']]),
                fn () => $client->sendBatch([['recipient' => '', 'content' => 'Empty recipient']]),
                fn () => $client->sendBatch([['recipient' => null, 'content' => 'Invalid recipient']]),
                fn () => $client->sendBatch([
                    ['recipient' => '+447700900123', 'content' => 'Valid first message'],
                    ['recipient' => 123, 'content' => 'Invalid later recipient'],
                ]),
            ];

            foreach ($operations as $operation) {
                try {
                    $operation();
                    self::fail('Expected original recipient validation to fail in sandbox mode.');
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString('recipient', strtolower($exception->getMessage()));
                }
            }
        }

        self::assertSame('', file_get_contents(self::$logPath));
    }

    public function testItRejectsUnknownProperties(): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl);
        self::assertFalse(isset($client->sandBox));

        try {
            $client->sandBox = 1;
            self::fail('Expected an unknown property assignment error.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Unknown property', $exception->getMessage());
        }

        self::assertSame(0, $client->sandbox);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown property');
        $client->sandBox;
    }

    public function testItThrowsForInvalidJsonAndHttpFailures(): void
    {
        $invalidJsonClient = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl . '/invalid-json');
        $invalidJsonClient->sandbox = 2;
        try {
            $invalidJsonClient->send('+447700900123', 'Hello');
            self::fail('Expected invalid JSON failure.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('invalid JSON', $exception->getMessage());
        }

        $httpFailureClient = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl . '/error');
        $httpFailureClient->sandbox = 2;
        try {
            $httpFailureClient->send('+447700900123', 'Hello');
            self::fail('Expected HTTP failure.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('HTTP 401', $exception->getMessage());
            self::assertStringNotContainsString('test-api-key', $exception->getMessage());
        }
    }

    public function testItThrowsForCurlConnectionFailures(): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', 'http://127.0.0.1:1', 1);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cURL error');

        $client->send('+447700900123', 'Hello');
    }

    public function testItRejectsInvalidInputBeforeMakingARequest(): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl);

        try {
            $client->send('', 'Hello');
            self::fail('Expected an empty recipient error.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Recipient', $exception->getMessage());
        }

        try {
            $client->send('+447700900123', 'Hello', null, ['sendAtUtc' => '2026-07-21T12:00:00Z']);
            self::fail('Expected an invalid date error.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('DateTimeInterface', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unicode');

        $client->send('+447700900123', 'Hello', null, ['unicode' => 'allow']);
    }

    public function testItRejectsMissingBatchFieldsAndUnsupportedOptions(): void
    {
        $client = new PureSms('test-api-key', 'DefaultSender', self::$baseUrl);

        try {
            $client->sendBatch([['content' => 'Missing recipient']]);
            self::fail('Expected a missing batch field error.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('recipient and content', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unsupported option');
        $client->send('+447700900123', 'Hello', null, ['unknown' => true]);
    }

    public function testItVerifiesWebhookSignaturesInConstantTime(): void
    {
        $payload = '{"id":"evt_123","eventType":1}';
        $timestamp = '1736937000';
        $secret = 'webhook-secret';
        $signature = 'xsSOjC8SdEID77BwImeaD/TKPdXNtrfLSbeCLFKasjI=';

        self::assertTrue(PureSms::verifyWebhookSignature($payload, $signature, $timestamp, $secret));
        self::assertFalse(PureSms::verifyWebhookSignature($payload, $signature . 'x', $timestamp, $secret));
    }

    public function testItNormalisesUkPhoneNumbersToE164(): void
    {
        self::assertSame('+447590123456', PureSms::toE164('07590123456'));
        self::assertSame('+447590123456', PureSms::toE164('447590123456'));
        self::assertSame('+447590123456', PureSms::toE164('4407590123456'));
        self::assertSame('+447590123456', PureSms::toE164('+44 (0)7590 123456'));
        self::assertSame('+447590123456', PureSms::toE164('0044 7590-123456'));
        self::assertSame('+447590123456', PureSms::toE164(7590123456));
        self::assertSame('+447590123456', PureSms::formatNumber('07590123456'));
    }

    public function testItNormalisesInternationalNumbersAndSupportsAnotherNationalCountryCode(): void
    {
        self::assertSame('+14155550123', PureSms::toE164('+1 (415) 555-0123'));
        self::assertSame('+14155550123', PureSms::toE164('415 555 0123', 1));
        self::assertSame('+14155550123', PureSms::formatNumber('415 555 0123', 1));
    }

    public function testItRejectsInvalidE164PhoneNumberInput(): void
    {
        try {
            PureSms::toE164('not a number');
            self::fail('Expected invalid phone number error.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Phone number', $exception->getMessage());
        }

        try {
            PureSms::toE164('07590123456', '0');
            self::fail('Expected invalid country calling code error.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Country calling code', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('valid-length E.164');
        PureSms::toE164('+01');
    }

    /** @return array{method: string, path: string, headers: array<string, string>, json: array<string, mixed>|null} */
    private function lastRequest(): array
    {
        $lines = file(self::$logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertNotFalse($lines);
        self::assertNotSame([], $lines, 'Fixture server did not receive a request.');

        $request = json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($request);

        return $request;
    }

    private static function findAvailablePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            self::fail('Unable to reserve a local port: ' . $errorMessage);
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }

    private static function waitForServer(int $port): void
    {
        for ($attempt = 0; $attempt < 30; ++$attempt) {
            $connection = @fsockopen('127.0.0.1', $port);
            if ($connection !== false) {
                fclose($connection);

                return;
            }

            usleep(100_000);
        }

        self::fail('Fixture server did not start.');
    }
}
