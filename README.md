# Mailvetted for PHP

[![Packagist](https://img.shields.io/packagist/v/mailvetted/mailvetted-php)](https://packagist.org/packages/mailvetted/mailvetted-php)
[![Tests](https://github.com/mailvetted/mailvetted-php/actions/workflows/test.yml/badge.svg)](https://github.com/mailvetted/mailvetted-php/actions/workflows/test.yml)

Official PHP client for the [Mailvetted](https://mailvetted.com) email verification API: SMTP mailbox check,
catch-all, disposable and role detection, typo suggestions, bulk lists and an email finder.
PHP 8.1+, no dependencies beyond the curl and json extensions.

```bash
composer require mailvetted/mailvetted-php
```

## Quick start

Create an API key in your [account](https://mailvetted.com/account#api). A test key (`ev_test_...`) is free and
returns sample results.

```php
use Mailvetted\Mailvetted;

$mv = new Mailvetted('ev_live_...'); // or set MAILVETTED_API_KEY

$r = $mv->verify('jane@example.com');
echo $r['state'];  // deliverable / undeliverable / risky / unknown
echo $r['reason']; // e.g. mailbox_ok, mailbox_not_found, catch_all, disposable
echo $r['score'];  // 0-100
```

`unknown` results don't use credits. See [all fields](https://mailvetted.com/docs/api#fields).

## Validate a signup form

```php
$r = $mv->verify($_POST['email']);
if ($r['state'] === 'undeliverable' || $r['disposable']) {
    $error = $r['did_you_mean'] ? "Did you mean {$r['did_you_mean']}?" : 'Please use a real email address.';
}
```

## Bulk lists

```php
$results = $mv->verifyMany($addresses); // any size: batches of 500, waits until done
```

Or `createBatch($emails, $callbackUrl)` + `waitForBatch($id)`. `waitForBatch` also waits for the second check of
catch-all addresses.

## Webhooks

```php
$body = file_get_contents('php://input');
if (!Mailvetted::verifyWebhook($secret, $body, $_SERVER['HTTP_X_SIGNATURE'] ?? '')) {
    http_response_code(400);
    exit;
}
$batch = json_decode($body, true);
```

The secret is under Account > API > Webhook signing secret.

## Find an email

```php
$hit = $mv->find(['full_name' => 'Jane Doe', 'domain' => 'example.com']);
```

Credits are only used when an address is found.

## Errors

```php
use Mailvetted\Exception\{InvalidRequestException, InsufficientCreditsException, RateLimitException, MailvettedException};

try {
    $mv->verify($email);
} catch (InvalidRequestException $e) {        // 422
} catch (InsufficientCreditsException $e) {   // 402
} catch (RateLimitException $e) {             // 429 after retries; $e->getRetryAfter()
} catch (MailvettedException $e) {            // $e->getStatus(), $e->getErrorCode(), $e->getMessage()
}
```

Rate limits are retried automatically. `$mv->rateLimit` holds the limits from the last response.

## Test key results

With a test key the part before `@` picks the sample result: `deliverable@`, `undeliverable@`, `risky@`,
`catchall@`, `disposable@`, `role@`, `unknown@`.

## Links

[API docs](https://mailvetted.com/docs/api) · [Pricing](https://mailvetted.com/pricing) ·
[Open data](https://mailvetted.com/open-data)

## License

MIT
