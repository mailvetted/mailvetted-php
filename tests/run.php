<?php

declare(strict_types=1);

// Dependency-free test runner: php tests/run.php
spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/../src/' . str_replace(['Mailvetted\\', '\\'], ['', '/'], $class) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

use Mailvetted\Exception\ConnectionException;
use Mailvetted\Exception\InsufficientCreditsException;
use Mailvetted\Exception\InvalidRequestException;
use Mailvetted\Exception\AuthenticationException;
use Mailvetted\Exception\RateLimitException;
use Mailvetted\Mailvetted;

$failed = 0;
$passed = 0;
function check(string $name, callable $fn): void
{
    global $failed, $passed;
    try {
        $fn();
        $passed++;
        echo "ok   $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL $name: " . $e->getMessage() . "\n";
    }
}
function same($a, $b, string $msg = ''): void
{
    if ($a !== $b) {
        throw new RuntimeException($msg . ' expected ' . var_export($b, true) . ' got ' . var_export($a, true));
    }
}
function fake(array &$calls, array ...$replies): callable
{
    return static function (string $method, string $url, array $headers, ?string $body) use (&$calls, &$replies) {
        $calls[] = compact('method', 'url', 'headers', 'body');
        $r = array_shift($replies);
        if (($r[0] ?? null) instanceof Throwable) {
            throw $r[0];
        }
        [$status, $data, $h] = $r + [200, [], []];
        return [$status, $h + ['X-RateLimit-Limit' => '60', 'X-RateLimit-Remaining' => '59'], json_encode($data)];
    };
}
function client(callable $t): Mailvetted
{
    $mv = new Mailvetted('ev_test_x', ['transport' => $t, 'base_url' => 'https://mailvetted.com']);
    $mv->sleeper = static fn (int $s) => null;
    return $mv;
}

check('verify sends headers', function () {
    $calls = [];
    $mv = client(fake($calls, [200, ['state' => 'deliverable']]));
    same($mv->verify('jane@example.com', true)['state'], 'deliverable');
    same($calls[0]['url'], 'https://mailvetted.com/api/v1/verify?email=jane%40example.com&activity=true');
    same($calls[0]['headers']['Authorization'], 'Bearer ev_test_x');
    same($calls[0]['headers']['X-Client'], 'mailvetted-php/' . Mailvetted::VERSION);
    same($mv->rateLimit, ['limit' => 60, 'remaining' => 59]);
});

check('errors map to classes', function () {
    foreach ([401 => AuthenticationException::class, 402 => InsufficientCreditsException::class, 422 => InvalidRequestException::class] as $st => $cls) {
        $calls = [];
        try {
            client(fake($calls, [$st, ['error' => ['code' => 'c', 'message' => 'm']]]))->verify('x');
            throw new RuntimeException('no exception');
        } catch (\Mailvetted\Exception\MailvettedException $e) {
            same(get_class($e), $cls);
            same([$e->getStatus(), $e->getErrorCode(), $e->getMessage()], [$st, 'c', 'm']);
        }
    }
});

check('rate limit retried then raised', function () {
    $lim = [429, ['error' => ['code' => 'rate_limited', 'message' => 'slow']], ['Retry-After' => '2']];
    $calls = [];
    same(client(fake($calls, $lim, [200, ['state' => 'deliverable']]))->verify('a@b.co')['state'], 'deliverable');
    $calls = [];
    try {
        client(fake($calls, $lim, $lim, $lim))->verify('a@b.co');
        throw new RuntimeException('no exception');
    } catch (RateLimitException $e) {
        same($e->getRetryAfter(), 2);
        same(count($calls), 3);
    }
});

check('POST not repeated after network error', function () {
    $calls = [];
    try {
        client(fake($calls, [new ConnectionException('boom')]))->createBatch(['a@b.co']);
        throw new RuntimeException('no exception');
    } catch (ConnectionException) {
        same(count($calls), 1);
    }
});

check('verifyMany chunks and keeps order', function () {
    $emails = [];
    for ($i = 0; $i < 600; $i++) {
        $emails[] = "u$i@x.co";
    }
    $emails[] = 'U0@x.co';
    $replies = [];
    foreach ([[0, 500, 1], [500, 600, 2]] as [$s, $e, $id]) {
        $res = [];
        for ($i = $s; $i < $e; $i++) {
            $res[] = ['email' => "u$i@x.co", 'state' => 'deliverable'];
        }
        $replies[] = [200, ['id' => $id, 'status' => 'queued']];
        $replies[] = [200, ['id' => $id, 'status' => 'completed', 'catch_all_final' => false]];
        $replies[] = [200, ['id' => $id, 'status' => 'completed', 'catch_all_final' => true, 'emails' => $res]];
    }
    $calls = [];
    $out = client(fake($calls, ...$replies))->verifyMany($emails);
    same(count($out), 601);
    same($out[599]['email'], 'u599@x.co');
    same($out[600]['email'], 'u0@x.co');
});

check('webhook signature', function () {
    $body = '{"id": 1}';
    $ts = 1800000000;
    $h = "t=$ts,v1=" . hash_hmac('sha256', "$ts.$body", 'secret');
    same(Mailvetted::verifyWebhook('secret', $body, $h, 300, $ts + 10), true);
    same(Mailvetted::verifyWebhook('secret', $body . ' ', $h, 300, $ts + 10), false);
    same(Mailvetted::verifyWebhook('other', $body, $h, 300, $ts + 10), false);
    same(Mailvetted::verifyWebhook('secret', $body, $h, 300, $ts + 1000), false);
    same(Mailvetted::verifyWebhook('secret', $body, 'garbage', 300, $ts), false);
});

if (getenv('MAILVETTED_TEST_KEY')) {
    check('live with a test key', function () {
        $mv = new Mailvetted(getenv('MAILVETTED_TEST_KEY'));
        same($mv->verify('undeliverable@example.com')['state'], 'undeliverable');
        same($mv->account()['test_key'], true);
        try {
            $mv->verify('not-an-email');
            throw new RuntimeException('no exception');
        } catch (InvalidRequestException) {
        }
        $b = $mv->createBatch(['deliverable@example.com', 'risky@example.com']);
        same($mv->waitForBatch((int) $b['id'])['status'], 'completed');
        same($mv->find(['full_name' => 'Jane Doe', 'domain' => 'example.com'])['email'], 'jane.doe@example.com');
    });
}

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
