# PureSMS PHP SDK

[![PHP 8.1](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.1.yml/badge.svg?branch=master)](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.1.yml)
[![PHP 8.2](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.2.yml/badge.svg?branch=master)](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.2.yml)
[![PHP 8.3](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.3.yml/badge.svg?branch=master)](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.3.yml)
[![PHP 8.4](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.4.yml/badge.svg?branch=master)](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.4.yml)
[![PHP 8.5](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.5.yml/badge.svg?branch=master)](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.5.yml)
[![PHP 8.6](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.6.yml/badge.svg?branch=master)](https://github.com/mrl22/puresms-sdk/actions/workflows/php-8.6.yml)

An unofficial, dependency-free PHP 8.1+ client for the [PureSMS API](https://puresms.uk/Developers). It provides synchronous single and batch sending, scheduled-message cancellation, and webhook HMAC verification.

> This is an independent community project. It is not affiliated with, endorsed by, or supported by PureSMS or Divergent.

## Requirements

- PHP 8.1 or later
- PHP's `ext-curl` extension

## Installation

### Composer

```sh
composer require mrl22/puresms-sdk
```

### Without Composer

Download the release you want from the [GitHub tags page](https://github.com/mrl22/puresms-sdk/tags), then copy `src/PureSms.php` into your project. The SDK has no Composer runtime dependencies, so include that file directly:

```php
<?php

require_once __DIR__ . '/lib/PureSms.php';

use PureSms\PureSms;

$sms = new PureSms('your-api-key', 'YourSender');
```

Keep the file under your application’s normal source control and replace it deliberately when upgrading; do not download PHP source at runtime. PHP 8.1+ and `ext-curl` are still required.

Create a PureSMS workspace and API key in the PureSMS dashboard before sending messages. Normal sending requires a provider-approved sender; the [Phone Simulator](https://the.divergent.guide/connect/sms/phone-simulator/) accepts any sender and works before your workspace goes live.

## Quick start

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use PureSms\PureSms;

$sms = new PureSms(
    apiKey: getenv('PURESMS_API_KEY'),
    defaultSender: 'YourSender'
);

$result = $sms->send('+447700900123', 'Your verification code is 123456');

echo $result['id'];
```

Recipient numbers should be supplied in E.164 form. The client verifies required non-empty fields and option types; PureSMS remains the authority for sender approval, destination, message-content, and other provider validation.

## Normalising phone numbers

`PureSms::formatNumber()` converts a phone number to E.164 form without making an API request. `PureSms::toE164()` is an equivalent alias. The formatter defaults to the UK calling code (`44`), so common UK forms all produce the same result:

```php
$recipient = PureSms::formatNumber('07590123456'); // +447590123456
PureSms::formatNumber('447590123456');             // +447590123456
PureSms::formatNumber('4407590123456');            // +447590123456
```

It accepts strings or integers and ignores spaces, hyphens, parentheses, and full stops. International `+` and `00` prefixes are recognised; the optional second argument supplies the country calling code for national numbers outside the UK:

```php
PureSms::formatNumber('415 555 0123', 1); // +14155550123
```

The helper formats numbers but cannot determine whether a number is active or valid for a particular national numbering plan.

## Sending SMS

```php
use DateTimeImmutable;
use DateTimeZone;

$result = $sms->send(
    recipient: '+447700900123',
    content: 'Your appointment is tomorrow at 10am.',
    options: [
        'sendAtUtc' => new DateTimeImmutable('2026-07-22 10:00:00', new DateTimeZone('UTC')),
        'clientReference' => 'appointment-123',
        'unicode' => 'Allow',
        'enableLinkShortening' => true,
    ]
);
```

`send()` returns PureSMS’s decoded JSON response, including `id` and `countryCode`.

To send a batch, make each item an associative array. The constructor’s `defaultSender` fills in a missing per-message sender.

```php
$result = $sms->sendBatch(
    messages: [
        [
            'recipient' => '+447700900123',
            'content' => 'First message',
            'clientReference' => 'customer-1',
        ],
        [
            'sender' => 'OtherSender',
            'recipient' => '+447700900124',
            'content' => 'Second message',
            'unicode' => 'Strip',
        ],
    ],
    options: [
        'enableLinkShortening' => false,
    ]
);

// A 207 multi-status response is returned normally:
var_dump($result['batchId'], $result['messageCount'], $result['errors']);
```

See [the API reference](docs/API.md) for all option keys, response shapes, and endpoint mappings.

## Sandbox / phone simulator

Set `$sms->sandbox` to replace outgoing recipients with a PureSMS simulator number:

| Value | Behaviour | Outgoing recipient |
| --- | --- | --- |
| `0` or `false` (default) | Normal sending | Original recipient |
| `1` or `true` | Simulated delivery | `+447700900001` |
| `2` | Simulated failure | `+447700900002` |
| `3` | Simulated delivery and reply | `+447700900003` |

```php
$sms->sandbox = true; // Equivalent to 1: delivers
$sms->send('+447700900123', 'Delivery test');

$sms->sandbox = 2;
$sms->send('+447700900123', 'Failure test');

$sms->sandbox = 3;
$sms->send('+447700900123', 'Reply test');

$sms->sandbox = false; // Equivalent to 0: resume normal sending
```

You can change the mode at any time. Each subsequent `send()` or `sendBatch()` uses the current setting; every recipient in a batch is replaced with the same selected simulator number. Original recipients must still be non-empty strings, and other input validation remains in effect. Already submitted messages, including scheduled messages, keep their submitted destinations. Cancellation methods continue to use the supplied message or batch ID in every mode.

Only the integers `0`–`3` and booleans are accepted. Invalid assignments (including strings such as `'1'`) immediately throw `InvalidArgumentException` and preserve the previous mode. Reading `$sms->sandbox` returns the normalised integer `0`–`3`.

These are real API requests using your API key, sender, content, and options. Simulator messages are free and produce provider delivery receipts, replies, and webhooks. Mode `2` reports a delivery failure asynchronously; it does not make `send()` throw just because that mode is selected. Transport and API errors still throw normally. See the [provider's simulator guide](https://the.divergent.guide/connect/sms/phone-simulator/) for timing and reply behaviour.

## Cancelling scheduled sends

```php
$sms->cancelScheduledSms('12345678');

$batchResult = $sms->cancelScheduledBatch('87654321');
echo $batchResult['cancelledCount'];
```

Only a scheduled message or batch that PureSMS considers cancellable can be cancelled.

## Webhook signatures

Read the request body before JSON decoding or otherwise transforming it. PureSMS signs the exact raw JSON body.

```php
$payload = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '';
$timestamp = $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? '';

if (!PureSms::verifyWebhookSignature(
    $payload,
    $signature,
    $timestamp,
    getenv('PURESMS_WEBHOOK_SECRET')
)) {
    http_response_code(401);
    exit;
}

$event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
http_response_code(204);
```

`verifyWebhookSignature()` performs a constant-time comparison but does not parse the event or apply timestamp/replay policy. See [webhook guidance](docs/WEBHOOKS.md) for expected event data and delivery behaviour.

## Errors and retries

- `InvalidArgumentException` indicates invalid local input, such as an empty sender or unsupported option.
- `RuntimeException` indicates cURL, JSON-encoding/decoding, or non-2xx HTTP failures. The HTTP status and a safely redacted, truncated response body are included when available.
- No automatic retries occur. Retrying an uncertain SMS send could create duplicate messages; implement idempotency and retry policy at the application layer.

Do not commit API keys or webhook secrets. See [SECURITY.md](SECURITY.md) for reporting guidance.

## Development

```sh
composer install
composer validate --strict
composer lint
composer test
```

Contributions are welcome under the [contribution guide](CONTRIBUTING.md). Releases follow [the release checklist](docs/RELEASING.md).
